import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:sqflite/sqflite.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/api/auth_interceptor.dart';
import '../../../core/storage/local_database.dart';
import '../domain/content.dart';

/// Result of a content sync.
class ContentResult {
  const ContentResult(
    this.content, {
    required this.fromCache,
    this.syncedAt,
    this.changed = false,
  });

  final EventContent content;

  /// True when the server could not be reached and the offline copy is shown.
  final bool fromCache;

  /// When the content was last confirmed up to date with the server.
  final DateTime? syncedAt;

  /// True when the server sent new content.
  final bool changed;
}

/// The event content bundle (program, artists, FAQ, info, news, contact, branding).
///
/// Stored as one JSON document per event in SQLite, so the whole experience works
/// offline. A sync sends the stored ETag: when nothing changed the server answers
/// 304 without a body and only the sync time is updated.
class ContentRepository {
  ContentRepository({required this.dio, required this.db});

  final Dio dio;
  final LocalDatabase db;

  Future<ContentResult?> cached(String eventId) async {
    final row = await _row(eventId);
    if (row == null) return null;
    return ContentResult(
      EventContent.fromJson(
        jsonDecode(row['json'] as String) as Map<String, dynamic>,
      ),
      fromCache: true,
      syncedAt: DateTime.parse(row['synced_at'] as String),
    );
  }

  /// Downloads the content if it changed. Falls back to the offline copy on network
  /// errors; a 404 (event no longer public) removes the copy.
  Future<ContentResult> sync(String eventId) async {
    final row = await _row(eventId);
    try {
      final response = await dio.get<Map<String, dynamic>>(
        '/public/events/$eventId/content',
        options: Options(
          extra: {AuthInterceptor.skipAuth: true},
          headers: {if (row != null) 'If-None-Match': '"${row['etag']}"'},
          validateStatus: (s) => s == 200 || s == 304,
        ),
      );
      final now = DateTime.now().toUtc();
      if (response.statusCode == 304 && row != null) {
        await db.db.update(
          'event_content',
          {'synced_at': now.toIso8601String()},
          where: 'event_id = ?',
          whereArgs: [eventId],
        );
        return ContentResult(
          EventContent.fromJson(
            jsonDecode(row['json'] as String) as Map<String, dynamic>,
          ),
          fromCache: false,
          syncedAt: now,
        );
      }
      final data = (response.data!['data'] as Map).cast<String, dynamic>();
      final etag =
          (response.headers.value('etag') ?? data['etag'] as String? ?? '')
              .replaceAll('"', '');
      final content = EventContent.fromJson(data);
      await db.db.insert('event_content', {
        'event_id': eventId,
        'etag': etag,
        'json': jsonEncode(data),
        'synced_at': now.toIso8601String(),
      }, conflictAlgorithm: ConflictAlgorithm.replace);
      return ContentResult(
        content,
        fromCache: false,
        syncedAt: now,
        changed: true,
      );
    } on DioException catch (e) {
      final error = ApiException.fromDio(e);
      if (error.status == 404) {
        await db.db.delete(
          'event_content',
          where: 'event_id = ?',
          whereArgs: [eventId],
        );
        throw error;
      }
      if (!error.isNetworkError || row == null) throw error;
      return (await cached(eventId))!;
    }
  }

  Future<Map<String, Object?>?> _row(String eventId) async {
    final rows = await db.db.query(
      'event_content',
      where: 'event_id = ?',
      whereArgs: [eventId],
      limit: 1,
    );
    return rows.isEmpty ? null : rows.first;
  }
}

/// Favorite performances, stored on the device. Changes are marked for the push
/// subscription sync, which sends them to the server once there is a connection.
class FavoritesRepository {
  FavoritesRepository(this.db);

  final LocalDatabase db;

  static String dirtyKey(String eventId) => 'push_dirty:$eventId';

  Future<Set<String>> all(String eventId) async {
    final rows = await db.db.query(
      'favorites',
      columns: ['performance_id'],
      where: 'event_id = ?',
      whereArgs: [eventId],
    );
    return rows.map((r) => r['performance_id'] as String).toSet();
  }

  Future<void> set(String eventId, String performanceId, bool favorite) async {
    if (favorite) {
      await db.db.insert('favorites', {
        'event_id': eventId,
        'performance_id': performanceId,
        'created_at': DateTime.now().toUtc().toIso8601String(),
      }, conflictAlgorithm: ConflictAlgorithm.ignore);
    } else {
      await db.db.delete(
        'favorites',
        where: 'event_id = ? AND performance_id = ?',
        whereArgs: [eventId, performanceId],
      );
    }
    await db.setState(dirtyKey(eventId), '1');
  }

  /// Drops favorites of performances that no longer exist in the content.
  Future<void> prune(String eventId, Set<String> existing) async {
    final current = await all(eventId);
    final gone = current.difference(existing);
    for (final id in gone) {
      await db.db.delete(
        'favorites',
        where: 'event_id = ? AND performance_id = ?',
        whereArgs: [eventId, id],
      );
    }
  }
}
