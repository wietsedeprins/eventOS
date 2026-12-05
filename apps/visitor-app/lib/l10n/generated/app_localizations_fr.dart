// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for French (`fr`).
class AppLocalizationsFr extends AppLocalizations {
  AppLocalizationsFr([String locale = 'fr']) : super(locale);

  @override
  String get tabProgram => 'Programme';

  @override
  String get tabNews => 'Actualités';

  @override
  String get tabWallet => 'Wallet';

  @override
  String get tabInfo => 'Infos';

  @override
  String get tabProfile => 'Profil';

  @override
  String get noEventTitle => 'Choisissez un événement';

  @override
  String get noEventBody =>
      'Choisissez l’événement auquel vous allez pour voir le programme, les actualités et les infos pratiques. Tout reste disponible hors ligne.';

  @override
  String get chooseEvent => 'Choisir un événement';

  @override
  String get switchEvent => 'Autre événement';

  @override
  String get followEvent => 'Voir le programme et les infos';

  @override
  String get allStages => 'Toutes les scènes';

  @override
  String get onlyFavorites => 'Mes favoris';

  @override
  String get nowPlaying => 'En cours';

  @override
  String get cancelled => 'Annulé';

  @override
  String get changed => 'Modifié';

  @override
  String get noPerformances => 'Aucun concert n’est encore programmé.';

  @override
  String get noFavorites =>
      'Vous n’avez pas encore de favoris pour ce jour. Touchez le cœur à côté d’un concert.';

  @override
  String addFavorite(String name) {
    return 'Ajouter $name aux favoris';
  }

  @override
  String removeFavorite(String name) {
    return 'Retirer $name des favoris';
  }

  @override
  String performanceSemantics(
    String artist,
    String stage,
    String start,
    String end,
  ) {
    return '$artist, $stage, de $start à $end';
  }

  @override
  String get artists => 'Artistes';

  @override
  String get performances => 'Concerts';

  @override
  String get links => 'Liens';

  @override
  String get news => 'Actualités';

  @override
  String get noNews =>
      'Pas encore d’actualités. Les mises à jour de l’organisateur apparaissent ici.';

  @override
  String get pinned => 'Épinglé';

  @override
  String get practicalInfo => 'Infos pratiques';

  @override
  String get faq => 'Questions fréquentes';

  @override
  String get contact => 'Contact';

  @override
  String get emergency => 'Numéro d’urgence';

  @override
  String get call => 'Appeler';

  @override
  String get email => 'E-mail';

  @override
  String get website => 'Site web';

  @override
  String get openingHours => 'Point info';

  @override
  String get aboutEvent => 'À propos de l’événement';

  @override
  String get location => 'Lieu';

  @override
  String get notifications => 'Notifications';

  @override
  String get notifyNews => 'Actualités et annonces';

  @override
  String get notifyProgram => 'Modifications de mes favoris';

  @override
  String get notificationsUnavailable =>
      'Les notifications push ne sont pas disponibles sur cet appareil.';

  @override
  String offlineSince(String time) {
    return 'Hors ligne : version du $time.';
  }

  @override
  String updatedAt(String time) {
    return 'Mis à jour : $time';
  }

  @override
  String get retry => 'Réessayer';

  @override
  String get loadError =>
      'Le contenu n’a pas pu être chargé. Vérifiez votre connexion.';

  @override
  String get searchProgram => 'Rechercher un artiste';

  @override
  String dayTab(String day) {
    return '$day';
  }

  @override
  String until(String time) {
    return 'jusqu’à $time';
  }

  @override
  String get favorites => 'Favoris';

  @override
  String get close => 'Fermer';

  @override
  String get language => 'Langue';

  @override
  String get readMore => 'Lire la suite';
}
