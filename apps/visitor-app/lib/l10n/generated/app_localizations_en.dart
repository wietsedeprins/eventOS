// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for English (`en`).
class AppLocalizationsEn extends AppLocalizations {
  AppLocalizationsEn([String locale = 'en']) : super(locale);

  @override
  String get tabProgram => 'Programme';

  @override
  String get tabNews => 'News';

  @override
  String get tabWallet => 'Wallet';

  @override
  String get tabInfo => 'Info';

  @override
  String get tabProfile => 'Profile';

  @override
  String get noEventTitle => 'Choose an event';

  @override
  String get noEventBody =>
      'Choose the event you are going to for the programme, news and practical info. Everything stays available offline.';

  @override
  String get chooseEvent => 'Choose event';

  @override
  String get switchEvent => 'Other event';

  @override
  String get followEvent => 'View programme and info';

  @override
  String get allStages => 'All stages';

  @override
  String get onlyFavorites => 'My favourites';

  @override
  String get nowPlaying => 'Now playing';

  @override
  String get cancelled => 'Cancelled';

  @override
  String get changed => 'Changed';

  @override
  String get noPerformances => 'No performances are scheduled yet.';

  @override
  String get noFavorites =>
      'You have no favourites for this day yet. Tap the heart next to a performance.';

  @override
  String addFavorite(String name) {
    return 'Add $name to favourites';
  }

  @override
  String removeFavorite(String name) {
    return 'Remove $name from favourites';
  }

  @override
  String performanceSemantics(
    String artist,
    String stage,
    String start,
    String end,
  ) {
    return '$artist, $stage, from $start to $end';
  }

  @override
  String get artists => 'Artists';

  @override
  String get performances => 'Performances';

  @override
  String get links => 'Links';

  @override
  String get news => 'News';

  @override
  String get noNews => 'No news yet. Updates from the organiser appear here.';

  @override
  String get pinned => 'Pinned';

  @override
  String get practicalInfo => 'Practical info';

  @override
  String get faq => 'Frequently asked questions';

  @override
  String get contact => 'Contact';

  @override
  String get emergency => 'Emergency number';

  @override
  String get call => 'Call';

  @override
  String get email => 'Email';

  @override
  String get website => 'Website';

  @override
  String get openingHours => 'Info point';

  @override
  String get aboutEvent => 'About the event';

  @override
  String get location => 'Location';

  @override
  String get notifications => 'Notifications';

  @override
  String get notifyNews => 'News and announcements';

  @override
  String get notifyProgram => 'Changes to my favourites';

  @override
  String get notificationsUnavailable =>
      'Push notifications are not available on this device.';

  @override
  String offlineSince(String time) {
    return 'Offline: showing the version from $time.';
  }

  @override
  String updatedAt(String time) {
    return 'Updated: $time';
  }

  @override
  String get retry => 'Try again';

  @override
  String get loadError =>
      'The content could not be loaded. Check your connection.';

  @override
  String get searchProgram => 'Search artist';

  @override
  String dayTab(String day) {
    return '$day';
  }

  @override
  String until(String time) {
    return 'until $time';
  }

  @override
  String get favorites => 'Favourites';

  @override
  String get close => 'Close';

  @override
  String get language => 'Language';

  @override
  String get readMore => 'Read more';
}
