import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:sqflite/sqflite.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/api/auth_interceptor.dart';
import '../../../core/storage/local_database.dart';
import '../domain/event.dart';

/// Result of a read that may come from the offline cache.
class Cached<T> {
  const Cached(this.value, {required this.fromCache, this.cachedAt});

  final T value;
  final bool fromCache;
  final DateTime? cachedAt;
}

/// Public event catalogue. Every successful fetch is stored in SQLite, so event
/// information (times, location, visitor info, branding) stays available offline.
class EventsRepository {
  EventsRepository({
    required this.dio,
    required this.db,
    this.organizationId,
  });

  static const selectedEventKey = 'selected_event_id';

  final Dio dio;
  final LocalDatabase db;

  /// Branded apps: only this organization's events (docs/BRANDED-APPS.md).
  final String? organizationId;

  Options get _public => Options(extra: {AuthInterceptor.skipAuth: true});

  Future<Cached<List<EventInfo>>> list({String? query}) async {
    try {
      final response = await dio.get<Map<String, dynamic>>(
        '/public/events',
        queryParameters: {
          if (query != null && query.isNotEmpty) 'q': query,
          if (organizationId != null && organizationId!.isNotEmpty)
            'organization': organizationId,
          'per_page': 50,
        },
        options: _public,
      );
      final events = (response.data!['data'] as List)
          .map((e) => EventInfo.fromJson(e as Map<String, dynamic>))
          .toList();
      await cacheAll(events);
      return Cached(events, fromCache: false);
    } on DioException catch (e) {
      final error = ApiException.fromDio(e);
      if (!error.isNetworkError) throw error;
      final cached = await cachedEvents();
      final q = query?.toLowerCase();
      final filtered = q == null || q.isEmpty
          ? cached
          : cached
                .where(
                  (ev) =>
                      ev.name.toLowerCase().contains(q) ||
                      ev.location.short.toLowerCase().contains(q),
                )
                .toList();
      return Cached(filtered, fromCache: true, cachedAt: await _lastCachedAt());
    }
  }

  Future<Cached<EventInfo>> get(String id) async {
    try {
      final response = await dio.get<Map<String, dynamic>>(
        '/public/events/$id',
        options: _public,
      );
      final event = EventInfo.fromJson(
        response.data!['data'] as Map<String, dynamic>,
      );
      await cacheAll([event]);
      return Cached(event, fromCache: false);
    } on DioException catch (e) {
      final error = ApiException.fromDio(e);
      if (error.status == 404) {
        // No longer public: drop the stale copy.
        await db.db.delete('events', where: 'id = ?', whereArgs: [id]);
        throw error;
      }
      if (!error.isNetworkError) throw error;
      final cached = await cachedEvent(id);
      if (cached == null) throw error;
      return Cached(cached, fromCache: true, cachedAt: await _lastCachedAt(id));
    }
  }

  Future<void> cacheAll(List<EventInfo> events) async {
    final now = DateTime.now().toUtc().toIso8601String();
    final batch = db.db.batch();
    for (final event in events) {
      batch.insert('events', {
        'id': event.id,
        'json': jsonEncode(event.json),
        'starts_at': event.startsAt.toUtc().toIso8601String(),
        'cached_at': now,
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    }
    await batch.commit(noResult: true);
  }

  Future<List<EventInfo>> cachedEvents() async {
    final rows = await db.db.query('events', orderBy: 'starts_at ASC');
    return rows
        .map(
          (r) => EventInfo.fromJson(
            jsonDecode(r['json'] as String) as Map<String, dynamic>,
          ),
        )
        .toList();
  }

  Future<EventInfo?> cachedEvent(String id) async {
    final rows = await db.db.query(
      'events',
      where: 'id = ?',
      whereArgs: [id],
      limit: 1,
    );
    return rows.isEmpty
        ? null
        : EventInfo.fromJson(
            jsonDecode(rows.first['json'] as String) as Map<String, dynamic>,
          );
  }

  Future<DateTime?> _lastCachedAt([String? id]) async {
    final rows = await db.db.query(
      'events',
      columns: ['MAX(cached_at) AS at'],
      where: id != null ? 'id = ?' : null,
      whereArgs: id != null ? [id] : null,
    );
    final at = rows.first['at'] as String?;
    return at == null ? null : DateTime.parse(at);
  }

  Future<String?> selectedEventId() => db.getMeta(selectedEventKey);

  Future<void> setSelectedEventId(String? id) =>
      db.setMeta(selectedEventKey, id);
}
