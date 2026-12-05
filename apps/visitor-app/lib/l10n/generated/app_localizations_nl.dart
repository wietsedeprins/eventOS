// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for Dutch Flemish (`nl`).
class AppLocalizationsNl extends AppLocalizations {
  AppLocalizationsNl([String locale = 'nl']) : super(locale);

  @override
  String get tabProgram => 'Programma';

  @override
  String get tabNews => 'Nieuws';

  @override
  String get tabWallet => 'Wallet';

  @override
  String get tabInfo => 'Info';

  @override
  String get tabProfile => 'Profiel';

  @override
  String get noEventTitle => 'Kies een evenement';

  @override
  String get noEventBody =>
      'Kies het evenement waar je naartoe gaat om het programma, nieuws en praktische info te zien. Alles blijft ook offline beschikbaar.';

  @override
  String get chooseEvent => 'Evenement kiezen';

  @override
  String get switchEvent => 'Ander evenement';

  @override
  String get followEvent => 'Programma en info bekijken';

  @override
  String get allStages => 'Alle podia';

  @override
  String get onlyFavorites => 'Mijn favorieten';

  @override
  String get nowPlaying => 'Nu bezig';

  @override
  String get cancelled => 'Geannuleerd';

  @override
  String get changed => 'Gewijzigd';

  @override
  String get noPerformances => 'Er staan nog geen optredens op het programma.';

  @override
  String get noFavorites =>
      'Je hebt nog geen favorieten voor deze dag. Tik op het hartje bij een optreden.';

  @override
  String addFavorite(String name) {
    return '$name toevoegen aan favorieten';
  }

  @override
  String removeFavorite(String name) {
    return '$name verwijderen uit favorieten';
  }

  @override
  String performanceSemantics(
    String artist,
    String stage,
    String start,
    String end,
  ) {
    return '$artist, $stage, van $start tot $end';
  }

  @override
  String get artists => 'Artiesten';

  @override
  String get performances => 'Optredens';

  @override
  String get links => 'Links';

  @override
  String get news => 'Nieuws';

  @override
  String get noNews =>
      'Nog geen nieuws. Je krijgt hier updates van de organisatie.';

  @override
  String get pinned => 'Vastgepind';

  @override
  String get practicalInfo => 'Praktische info';

  @override
  String get faq => 'Veelgestelde vragen';

  @override
  String get contact => 'Contact';

  @override
  String get emergency => 'Noodnummer';

  @override
  String get call => 'Bellen';

  @override
  String get email => 'E-mail';

  @override
  String get website => 'Website';

  @override
  String get openingHours => 'Infopunt';

  @override
  String get aboutEvent => 'Over het evenement';

  @override
  String get location => 'Locatie';

  @override
  String get notifications => 'Meldingen';

  @override
  String get notifyNews => 'Nieuws en mededelingen';

  @override
  String get notifyProgram => 'Wijzigingen aan mijn favorieten';

  @override
  String get notificationsUnavailable =>
      'Pushmeldingen zijn niet beschikbaar op dit toestel.';

  @override
  String offlineSince(String time) {
    return 'Offline: je ziet de versie van $time.';
  }

  @override
  String updatedAt(String time) {
    return 'Bijgewerkt: $time';
  }

  @override
  String get retry => 'Opnieuw proberen';

  @override
  String get loadError =>
      'De inhoud kon niet geladen worden. Controleer je verbinding.';

  @override
  String get searchProgram => 'Zoek artiest';

  @override
  String dayTab(String day) {
    return '$day';
  }

  @override
  String until(String time) {
    return 'tot $time';
  }

  @override
  String get favorites => 'Favorieten';

  @override
  String get close => 'Sluiten';

  @override
  String get language => 'Taal';

  @override
  String get readMore => 'Lees meer';
}
