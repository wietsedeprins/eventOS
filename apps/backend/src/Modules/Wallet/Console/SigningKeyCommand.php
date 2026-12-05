<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Console;

use EventOS\Modules\Wallet\SnapshotSigner;
use Illuminate\Console\Command;

final class SigningKeyCommand extends Command
{
    protected $signature = 'eventos:signing-key {--show : Only show the public key of the configured key}';

    protected $description = 'Generate an Ed25519 key for signing wallet snapshots (EVENTOS_SNAPSHOT_SIGNING_KEY)';

    public function handle(SnapshotSigner $signer): int
    {
        if ($this->option('show')) {
            $this->line('key_id:     '.$signer->keyId());
            $this->line('public_key: '.rtrim(strtr(base64_encode($signer->publicKey()), '+/', '-_'), '='));

            return self::SUCCESS;
        }

        $this->line('Zet deze waarde in .env (geheim, niet in git) en herstart de app:');
        $this->newLine();
        $this->line('EVENTOS_SNAPSHOT_SIGNING_KEY='.SnapshotSigner::generateSeed());
        $this->newLine();
        $this->warn('Een nieuwe sleutel maakt eerder ondertekende snapshots in de app ongeldig tot ze vernieuwd worden.');

        return self::SUCCESS;
    }
}
