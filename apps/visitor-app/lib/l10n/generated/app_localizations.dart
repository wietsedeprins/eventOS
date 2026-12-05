import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:intl/intl.dart' as intl;

import 'app_localizations_en.dart';
import 'app_localizations_fr.dart';
import 'app_localizations_nl.dart';

// ignore_for_file: type=lint

/// Callers can lookup localized strings with an instance of AppLocalizations
/// returned by `AppLocalizations.of(context)`.
///
/// Applications need to include `AppLocalizations.delegate()` in their app's
/// `localizationDelegates` list, and the locales they support in the app's
/// `supportedLocales` list. For example:
///
/// ```dart
/// import 'generated/app_localizations.dart';
///
/// return MaterialApp(
///   localizationsDelegates: AppLocalizations.localizationsDelegates,
///   supportedLocales: AppLocalizations.supportedLocales,
///   home: MyApplicationHome(),
/// );
/// ```
///
/// ## Update pubspec.yaml
///
/// Please make sure to update your pubspec.yaml to include the following
/// packages:
///
/// ```yaml
/// dependencies:
///   # Internationalization support.
///   flutter_localizations:
///     sdk: flutter
///   intl: any # Use the pinned version from flutter_localizations
///
///   # Rest of dependencies
/// ```
///
/// ## iOS Applications
///
/// iOS applications define key application metadata, including supported
/// locales, in an Info.plist file that is built into the application bundle.
/// To configure the locales supported by your app, you’ll need to edit this
/// file.
///
/// First, open your project’s ios/Runner.xcworkspace Xcode workspace file.
/// Then, in the Project Navigator, open the Info.plist file under the Runner
/// project’s Runner folder.
///
/// Next, select the Information Property List item, select Add Item from the
/// Editor menu, then select Localizations from the pop-up menu.
///
/// Select and expand the newly-created Localizations item then, for each
/// locale your application supports, add a new item and select the locale
/// you wish to add from the pop-up menu in the Value field. This list should
/// be consistent with the languages listed in the AppLocalizations.supportedLocales
/// property.
abstract class AppLocalizations {
  AppLocalizations(String locale)
    : localeName = intl.Intl.canonicalizedLocale(locale.toString());

  final String localeName;

  static AppLocalizations of(BuildContext context) {
    return Localizations.of<AppLocalizations>(context, AppLocalizations)!;
  }

  static const LocalizationsDelegate<AppLocalizations> delegate =
      _AppLocalizationsDelegate();

  /// A list of this localizations delegate along with the default localizations
  /// delegates.
  ///
  /// Returns a list of localizations delegates containing this delegate along with
  /// GlobalMaterialLocalizations.delegate, GlobalCupertinoLocalizations.delegate,
  /// and GlobalWidgetsLocalizations.delegate.
  ///
  /// Additional delegates can be added by appending to this list in
  /// MaterialApp. This list does not have to be used at all if a custom list
  /// of delegates is preferred or required.
  static const List<LocalizationsDelegate<dynamic>> localizationsDelegates =
      <LocalizationsDelegate<dynamic>>[
        delegate,
        GlobalMaterialLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
      ];

  /// A list of this localizations delegate's supported locales.
  static const List<Locale> supportedLocales = <Locale>[
    Locale('en'),
    Locale('fr'),
    Locale('nl'),
  ];

  /// No description provided for @tabProgram.
  ///
  /// In nl, this message translates to:
  /// **'Programma'**
  String get tabProgram;

  /// No description provided for @tabNews.
  ///
  /// In nl, this message translates to:
  /// **'Nieuws'**
  String get tabNews;

  /// No description provided for @tabWallet.
  ///
  /// In nl, this message translates to:
  /// **'Wallet'**
  String get tabWallet;

  /// No description provided for @tabInfo.
  ///
  /// In nl, this message translates to:
  /// **'Info'**
  String get tabInfo;

  /// No description provided for @tabProfile.
  ///
  /// In nl, this message translates to:
  /// **'Profiel'**
  String get tabProfile;

  /// No description provided for @noEventTitle.
  ///
  /// In nl, this message translates to:
  /// **'Kies een evenement'**
  String get noEventTitle;

  /// No description provided for @noEventBody.
  ///
  /// In nl, this message translates to:
  /// **'Kies het evenement waar je naartoe gaat om het programma, nieuws en praktische info te zien. Alles blijft ook offline beschikbaar.'**
  String get noEventBody;

  /// No description provided for @chooseEvent.
  ///
  /// In nl, this message translates to:
  /// **'Evenement kiezen'**
  String get chooseEvent;

  /// No description provided for @switchEvent.
  ///
  /// In nl, this message translates to:
  /// **'Ander evenement'**
  String get switchEvent;

  /// No description provided for @followEvent.
  ///
  /// In nl, this message translates to:
  /// **'Programma en info bekijken'**
  String get followEvent;

  /// No description provided for @allStages.
  ///
  /// In nl, this message translates to:
  /// **'Alle podia'**
  String get allStages;

  /// No description provided for @onlyFavorites.
  ///
  /// In nl, this message translates to:
  /// **'Mijn favorieten'**
  String get onlyFavorites;

  /// No description provided for @nowPlaying.
  ///
  /// In nl, this message translates to:
  /// **'Nu bezig'**
  String get nowPlaying;

  /// No description provided for @cancelled.
  ///
  /// In nl, this message translates to:
  /// **'Geannuleerd'**
  String get cancelled;

  /// No description provided for @changed.
  ///
  /// In nl, this message translates to:
  /// **'Gewijzigd'**
  String get changed;

  /// No description provided for @noPerformances.
  ///
  /// In nl, this message translates to:
  /// **'Er staan nog geen optredens op het programma.'**
  String get noPerformances;

  /// No description provided for @noFavorites.
  ///
  /// In nl, this message translates to:
  /// **'Je hebt nog geen favorieten voor deze dag. Tik op het hartje bij een optreden.'**
  String get noFavorites;

  /// No description provided for @addFavorite.
  ///
  /// In nl, this message translates to:
  /// **'{name} toevoegen aan favorieten'**
  String addFavorite(String name);

  /// No description provided for @removeFavorite.
  ///
  /// In nl, this message translates to:
  /// **'{name} verwijderen uit favorieten'**
  String removeFavorite(String name);

  /// No description provided for @performanceSemantics.
  ///
  /// In nl, this message translates to:
  /// **'{artist}, {stage}, van {start} tot {end}'**
  String performanceSemantics(
    String artist,
    String stage,
    String start,
    String end,
  );

  /// No description provided for @artists.
  ///
  /// In nl, this message translates to:
  /// **'Artiesten'**
  String get artists;

  /// No description provided for @performances.
  ///
  /// In nl, this message translates to:
  /// **'Optredens'**
  String get performances;

  /// No description provided for @links.
  ///
  /// In nl, this message translates to:
  /// **'Links'**
  String get links;

  /// No description provided for @news.
  ///
  /// In nl, this message translates to:
  /// **'Nieuws'**
  String get news;

  /// No description provided for @noNews.
  ///
  /// In nl, this message translates to:
  /// **'Nog geen nieuws. Je krijgt hier updates van de organisatie.'**
  String get noNews;

  /// No description provided for @pinned.
  ///
  /// In nl, this message translates to:
  /// **'Vastgepind'**
  String get pinned;

  /// No description provided for @practicalInfo.
  ///
  /// In nl, this message translates to:
  /// **'Praktische info'**
  String get practicalInfo;

  /// No description provided for @faq.
  ///
  /// In nl, this message translates to:
  /// **'Veelgestelde vragen'**
  String get faq;

  /// No description provided for @contact.
  ///
  /// In nl, this message translates to:
  /// **'Contact'**
  String get contact;

  /// No description provided for @emergency.
  ///
  /// In nl, this message translates to:
  /// **'Noodnummer'**
  String get emergency;

  /// No description provided for @call.
  ///
  /// In nl, this message translates to:
  /// **'Bellen'**
  String get call;

  /// No description provided for @email.
  ///
  /// In nl, this message translates to:
  /// **'E-mail'**
  String get email;

  /// No description provided for @website.
  ///
  /// In nl, this message translates to:
  /// **'Website'**
  String get website;

  /// No description provided for @openingHours.
  ///
  /// In nl, this message translates to:
  /// **'Infopunt'**
  String get openingHours;

  /// No description provided for @aboutEvent.
  ///
  /// In nl, this message translates to:
  /// **'Over het evenement'**
  String get aboutEvent;

  /// No description provided for @location.
  ///
  /// In nl, this message translates to:
  /// **'Locatie'**
  String get location;

  /// No description provided for @notifications.
  ///
  /// In nl, this message translates to:
  /// **'Meldingen'**
  String get notifications;

  /// No description provided for @notifyNews.
  ///
  /// In nl, this message translates to:
  /// **'Nieuws en mededelingen'**
  String get notifyNews;

  /// No description provided for @notifyProgram.
  ///
  /// In nl, this message translates to:
  /// **'Wijzigingen aan mijn favorieten'**
  String get notifyProgram;

  /// No description provided for @notificationsUnavailable.
  ///
  /// In nl, this message translates to:
  /// **'Pushmeldingen zijn niet beschikbaar op dit toestel.'**
  String get notificationsUnavailable;

  /// No description provided for @offlineSince.
  ///
  /// In nl, this message translates to:
  /// **'Offline: je ziet de versie van {time}.'**
  String offlineSince(String time);

  /// No description provided for @updatedAt.
  ///
  /// In nl, this message translates to:
  /// **'Bijgewerkt: {time}'**
  String updatedAt(String time);

  /// No description provided for @retry.
  ///
  /// In nl, this message translates to:
  /// **'Opnieuw proberen'**
  String get retry;

  /// No description provided for @loadError.
  ///
  /// In nl, this message translates to:
  /// **'De inhoud kon niet geladen worden. Controleer je verbinding.'**
  String get loadError;

  /// No description provided for @searchProgram.
  ///
  /// In nl, this message translates to:
  /// **'Zoek artiest'**
  String get searchProgram;

  /// No description provided for @dayTab.
  ///
  /// In nl, this message translates to:
  /// **'{day}'**
  String dayTab(String day);

  /// No description provided for @until.
  ///
  /// In nl, this message translates to:
  /// **'tot {time}'**
  String until(String time);

  /// No description provided for @favorites.
  ///
  /// In nl, this message translates to:
  /// **'Favorieten'**
  String get favorites;

  /// No description provided for @close.
  ///
  /// In nl, this message translates to:
  /// **'Sluiten'**
  String get close;

  /// No description provided for @language.
  ///
  /// In nl, this message translates to:
  /// **'Taal'**
  String get language;

  /// No description provided for @readMore.
  ///
  /// In nl, this message translates to:
  /// **'Lees meer'**
  String get readMore;
}

class _AppLocalizationsDelegate
    extends LocalizationsDelegate<AppLocalizations> {
  const _AppLocalizationsDelegate();

  @override
  Future<AppLocalizations> load(Locale locale) {
    return SynchronousFuture<AppLocalizations>(lookupAppLocalizations(locale));
  }

  @override
  bool isSupported(Locale locale) =>
      <String>['en', 'fr', 'nl'].contains(locale.languageCode);

  @override
  bool shouldReload(_AppLocalizationsDelegate old) => false;
}

AppLocalizations lookupAppLocalizations(Locale locale) {
  // Lookup logic when only language code is specified.
  switch (locale.languageCode) {
    case 'en':
      return AppLocalizationsEn();
    case 'fr':
      return AppLocalizationsFr();
    case 'nl':
      return AppLocalizationsNl();
  }

  throw FlutterError(
    'AppLocalizations.delegate failed to load unsupported locale "$locale". This is likely '
    'an issue with the localizations generation tool. Please file an issue '
    'on GitHub with a reproducible sample app and the gen-l10n configuration '
    'that was used.',
  );
}
