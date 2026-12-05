import 'package:eventos_offline/eventos_offline.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/catalog.dart';
import '../../core/theme.dart';

/// Why a payment was not approved, in words a cashier can act on.
String declineReason(String? code) => switch (code) {
  DeclineCode.invalidQr => 'QR-code ongeldig of verlopen — laat de klant de code vernieuwen',
  DeclineCode.noOfflineBudget => 'Geen offline budget voor deze wallet',
  DeclineCode.insufficientOfflineBudget => 'Onvoldoende saldo (offline budget)',
  DeclineCode.limitTransaction => 'Bedrag boven de offline limiet per betaling',
  DeclineCode.limitWallet || DeclineCode.limitTerminal => 'Offline limiet bereikt — wacht op synchronisatie',
  DeclineCode.offlineTooLong => 'Te lang offline — betalen kan pas na contact met de cloud',
  DeclineCode.deviceRevoked => 'Dit toestel is ingetrokken',
  DeclineCode.terminalInactive => 'Deze terminal is niet actief',
  DeclineCode.priceMismatch || DeclineCode.amountMismatch => 'Prijzen gewijzigd — het mandje wordt bijgewerkt',
  DeclineCode.staffNotSignedIn => 'Meld je opnieuw aan met je kassa-PIN',
  DeclineCode.staffNotAllowed => 'Je hebt geen toegang tot dit verkooppunt',
  DeclineCode.notConfigured => 'Local Server nog niet geconfigureerd',
  'not_a_wallet_qr' => 'Dit is geen EventOS-betaalcode',
  'abandoned' => 'Betaling afgebroken',
  'invalid_authorization' => 'Ongeldige autorisatie ontvangen',
  'unresolved_payment' => 'Een vorige betaling heeft nog geen antwoord',
  null => 'Geweigerd',
  _ => 'Geweigerd ($code)',
};

/// The unmistakable result: full-width colour, icon, big words, the amount.
class PaymentResultView extends StatelessWidget {
  const PaymentResultView({super.key, required this.status, required this.amount, this.code, this.children = const []});

  final PaymentStatus status;
  final int amount;
  final String? code;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final (Color color, IconData icon, String title, String? sub) = switch (status) {
      PaymentStatus.approved => (approvedColor, Icons.check_circle, 'BETAALD', null),
      PaymentStatus.declined => (declinedColor, Icons.cancel, 'NIET BETAALD', declineReason(code)),
      PaymentStatus.unknown => (warningColor, Icons.help, 'GEEN ANTWOORD', 'De Local Server antwoordde niet. Dit is NIET betaald tot het antwoord er is.'),
    };
    return Semantics(
      liveRegion: true,
      label: '$title ${money(amount)}${sub != null ? ', $sub' : ''}',
      child: Container(
        key: Key('result-${status.name}'),
        color: color,
        width: double.infinity,
        padding: const EdgeInsets.all(24),
        child: SafeArea(
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(icon, color: Colors.white, size: 140),
              Text(
                title,
                style: const TextStyle(color: Colors.white, fontSize: 48, fontWeight: FontWeight.w900, letterSpacing: 1),
              ),
              Text(
                money(amount),
                key: const Key('result-amount'),
                style: const TextStyle(color: Colors.white, fontSize: 36, fontWeight: FontWeight.w600),
              ),
              if (sub != null)
                Padding(
                  padding: const EdgeInsets.only(top: 16),
                  child: Text(
                    sub,
                    key: const Key('result-reason'),
                    textAlign: TextAlign.center,
                    style: const TextStyle(color: Colors.white, fontSize: 22),
                  ),
                ),
              const SizedBox(height: 32),
              ...children,
            ],
          ),
        ),
      ),
    );
  }
}

/// Buttons on white for use on a coloured result.
ButtonStyle onColour = FilledButton.styleFrom(backgroundColor: Colors.white, foregroundColor: Colors.black, minimumSize: const Size(280, 72));
ButtonStyle onColourOutlined = OutlinedButton.styleFrom(
  foregroundColor: Colors.white,
  side: const BorderSide(color: Colors.white, width: 2),
  minimumSize: const Size(280, 64),
);
