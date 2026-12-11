<?php

namespace App\Http\Controllers;

use App\Models\Commande;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

class MetricsController extends Controller
{
    public function __invoke()
    {
        $metrics = [];

        $this->gauge($metrics, 'hkc_app_info', 'Informations de version de Hot Koki Chaud', 1, [
            'environment' => app()->environment(),
            'version' => (string) config('app.version', 'unknown'),
        ]);

        $databaseUp = $this->available(fn () => DB::select('select 1'));
        $cacheUp = $this->available(function (): void {
            $key = 'metrics:health:'.bin2hex(random_bytes(8));
            Cache::put($key, true, 10);
            if (Cache::pull($key) !== true) {
                throw new \RuntimeException('Cache indisponible.');
            }
        });

        $this->gauge($metrics, 'hkc_database_up', 'Disponibilite de la base de donnees', $databaseUp ? 1 : 0);
        $this->gauge($metrics, 'hkc_cache_up', 'Disponibilite du cache Redis', $cacheUp ? 1 : 0);

        if ($databaseUp) {
            $this->businessMetrics($metrics);
        }

        $this->queueMetrics($metrics);

        return response(implode("\n", $metrics)."\n", 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<int, string> $metrics */
    private function businessMetrics(array &$metrics): void
    {
        foreach (['client', 'vendeur', 'admin'] as $role) {
            $this->gauge($metrics, 'hkc_users_total', 'Nombre de comptes actifs', User::query()
                ->where('role', $role)->count(), ['role' => $role]);
        }

        foreach (Commande::STATUTS as $statut) {
            $this->gauge($metrics, 'hkc_orders_total', 'Nombre de commandes par statut', Commande::query()
                ->where('statut', $statut)->count(), ['status' => $statut]);
        }

        $this->gauge($metrics, 'hkc_orders_created_24h', 'Commandes creees durant les dernieres 24 heures', Commande::query()
            ->where('created_at', '>=', now()->subDay())->count());

        foreach ([
            Paiement::STATUT_INITIE,
            Paiement::STATUT_EN_ATTENTE,
            Paiement::STATUT_REUSSI,
            Paiement::STATUT_ECHOUE,
            Paiement::STATUT_EXPIRE,
            Paiement::STATUT_ANNULE,
        ] as $statut) {
            $this->gauge($metrics, 'hkc_payments_total', 'Nombre de paiements par statut', Paiement::query()
                ->where('statut', $statut)->count(), ['status' => $statut]);
        }

        $this->gauge($metrics, 'hkc_payments_success_amount_xaf', 'Montant cumule des paiements reussis en XAF', (float) Paiement::query()
            ->where('statut', Paiement::STATUT_REUSSI)->sum('montant'));
    }

    /** @param array<int, string> $metrics */
    private function queueMetrics(array &$metrics): void
    {
        $pending = $this->valueOrNull(fn () => Queue::size());
        if ($pending !== null) {
            $this->gauge($metrics, 'hkc_queue_pending_jobs', 'Nombre de jobs en attente', $pending);
        }

        $failed = $this->valueOrNull(function (): int {
            $table = (string) config('queue.failed.table', 'failed_jobs');

            return Schema::hasTable($table) ? DB::table($table)->count() : 0;
        });
        if ($failed !== null) {
            $this->gauge($metrics, 'hkc_queue_failed_jobs', 'Nombre de jobs echoues conserves', $failed);
        }
    }

    private function available(callable $operation): bool
    {
        try {
            $operation();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function valueOrNull(callable $operation): int|float|null
    {
        try {
            return $operation();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<int, string> $metrics @param array<string, string> $labels */
    private function gauge(array &$metrics, string $name, string $help, int|float $value, array $labels = []): void
    {
        $metrics[] = "# HELP {$name} {$help}";
        $metrics[] = "# TYPE {$name} gauge";
        $labelText = collect($labels)->map(
            fn (string $labelValue, string $label) => $label.'="'.addcslashes($labelValue, "\\\"\n").'"'
        )->implode(',');
        $metrics[] = $name.($labelText === '' ? '' : '{'.$labelText.'}').' '.sprintf('%.6F', $value);
    }
}
