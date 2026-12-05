<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Http\Controllers;

use EventOS\Modules\Payments\Actions\ProcessPaymentWebhook;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Payments\Providers\SandboxPaymentProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The sandbox provider's hosted payment page. No card fields: the tester picks an outcome.
 * The outcome is delivered to EventOS as a signed webhook, exactly like a real provider.
 */
final class SandboxCheckoutController
{
    public function show(string $reference, PaymentProviderManager $providers): Response
    {
        $state = $this->sandbox($providers)->state($reference) ?? abort(404);
        $amount = number_format($state['amount'] / 100, 2, ',', '.');
        $open = $state['status'] === PaymentIntentStatus::Pending->value;
        $description = e($state['description']);
        $status = e($state['status']);
        $token = csrf_token();
        $action = e(route('sandbox.checkout.complete', $reference));

        $buttons = $open ? <<<HTML
            <form method="post" action="{$action}">
              <input type="hidden" name="_token" value="{$token}">
              <button name="outcome" value="succeeded" class="pay">Betalen</button>
              <button name="outcome" value="failed">Betaling laten mislukken</button>
              <button name="outcome" value="cancelled">Annuleren</button>
            </form>
        HTML : "<p>Status: <strong>{$status}</strong></p>";

        return response(<<<HTML
            <!DOCTYPE html>
            <html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
            <title>EventOS sandbox-betaling</title>
            <style>body{font-family:system-ui,sans-serif;max-width:28rem;margin:3rem auto;padding:0 1rem;color:#1f2933}
            .note{background:#fff4d6;padding:.75rem;border-radius:.5rem;font-size:.9rem}button{display:block;width:100%;margin:.5rem 0;padding:.8rem;border-radius:.5rem;border:1px solid #c5ccd3;background:#fff;font-size:1rem}
            .pay{background:#1d4ed8;color:#fff;border-color:#1d4ed8}</style></head>
            <body><h1>{$description}</h1><p style="font-size:2rem;margin:.5rem 0">€ {$amount}</p>
            <p class="note">Sandbox: er wordt geen echt geld verrekend en er worden geen kaartgegevens gevraagd.</p>
            {$buttons}</body></html>
        HTML);
    }

    public function complete(Request $request, string $reference, PaymentProviderManager $providers, ProcessPaymentWebhook $process): RedirectResponse|Response
    {
        $outcome = PaymentIntentStatus::tryFrom((string) $request->input('outcome'));
        if (! in_array($outcome, [PaymentIntentStatus::Succeeded, PaymentIntentStatus::Failed, PaymentIntentStatus::Cancelled], true)) {
            abort(422);
        }

        $sandbox = $this->sandbox($providers);
        $state = $sandbox->state($reference) ?? abort(404);
        $webhook = $sandbox->simulate($reference, $outcome);
        $process(SandboxPaymentProvider::KEY, $webhook['payload'], $webhook['headers'], $request->ip());

        return is_string($state['return_url']) && $state['return_url'] !== ''
            ? redirect()->away($state['return_url'])
            : redirect()->route('sandbox.checkout.show', $reference);
    }

    private function sandbox(PaymentProviderManager $providers): SandboxPaymentProvider
    {
        abort_unless($providers->has(SandboxPaymentProvider::KEY), 404);
        $provider = $providers->provider(SandboxPaymentProvider::KEY);
        abort_unless($provider instanceof SandboxPaymentProvider, 404);

        return $provider;
    }
}
