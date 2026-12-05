<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments;

use EventOS\Modules\Payments\Contracts\PaymentProvider;
use EventOS\Modules\Payments\Providers\SandboxPaymentProvider;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use LogicException;

/**
 * Resolves payment providers by key from config('eventos.payments'). Adding a real PSP means
 * implementing PaymentProvider and registering it here; nothing else changes.
 */
final class PaymentProviderManager
{
    /** @var array<string, PaymentProvider> */
    private array $resolved = [];

    public function __construct(private readonly Application $app) {}

    public function default(): PaymentProvider
    {
        return $this->provider((string) config('eventos.payments.default'));
    }

    public function provider(string $key): PaymentProvider
    {
        return $this->resolved[$key] ??= $this->make($key);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, (array) config('eventos.payments.providers', []))
            && (bool) config("eventos.payments.providers.{$key}.enabled", false);
    }

    /** Swap a provider at runtime (tests). */
    public function extend(string $key, PaymentProvider $provider): void
    {
        $this->resolved[$key] = $provider;
    }

    private function make(string $key): PaymentProvider
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException("Payment provider [{$key}] is not configured or not enabled.");
        }
        $config = (array) config("eventos.payments.providers.{$key}");

        return match ($key) {
            SandboxPaymentProvider::KEY => $this->sandbox($config),
            default => throw new InvalidArgumentException("No driver for payment provider [{$key}]."),
        };
    }

    /** @param  array<string, mixed>  $config */
    private function sandbox(array $config): SandboxPaymentProvider
    {
        if ($this->app->environment('production') && ! ($config['allow_in_production'] ?? false)) {
            throw new LogicException('The sandbox payment provider cannot be used in production.');
        }

        $secret = (string) ($config['webhook_secret'] ?? '');
        if ($secret === '') {
            // Development fallback, derived from the app key (never used in production).
            $secret = hash_hmac('sha256', 'eventos-sandbox-webhook', (string) config('app.key'));
        }

        return new SandboxPaymentProvider($this->app->make('cache')->store(), $secret, (int) ($config['tolerance_seconds'] ?? 300));
    }
}
