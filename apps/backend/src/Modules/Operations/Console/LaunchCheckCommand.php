<?php

declare(strict_types=1);

namespace EventOS\Modules\Operations\Console;

use EventOS\Modules\Operations\Readiness\ReadinessCheck;
use Illuminate\Console\Command;

/** `php artisan eventos:launch:check` – exits 1 when a check fails (usable as a deploy gate). */
final class LaunchCheckCommand extends Command
{
    protected $signature = 'eventos:launch:check {--json : Machine-readable output}';

    protected $description = 'Check the production readiness of this environment';

    public function handle(ReadinessCheck $check): int
    {
        $results = $check->run();
        $failed = array_filter($results, fn (array $r) => $r['status'] === ReadinessCheck::FAIL);
        $warned = array_filter($results, fn (array $r) => $r['status'] === ReadinessCheck::WARN);

        if ($this->option('json')) {
            $this->line((string) json_encode(['ready' => $failed === [], 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Gebied', 'Controle', 'Status', 'Detail'], array_map(fn (array $r) => [
                $r['area'], $r['check'], match ($r['status']) {
                    'pass' => '<info>ok</info>', 'warn' => '<comment>let op</comment>', default => '<error>FOUT</error>'
                }, $r['detail'],
            ], $results));
            $this->newLine();
            $failed === []
                ? $this->info(count($warned) === 0 ? 'Klaar voor productie.' : 'Geen blokkerende fouten; '.count($warned).' aandachtspunt(en) vragen een gedocumenteerde reden.')
                : $this->error(count($failed).' blokkerende fout(en). Niet in productie nemen.');
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
