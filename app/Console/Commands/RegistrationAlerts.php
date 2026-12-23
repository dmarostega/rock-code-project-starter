<?php

namespace App\Console\Commands;

use App\Services\RegistrationAlerts\AlertConfiguration;
use App\Services\RegistrationAlerts\AlertStore;
use App\Services\RegistrationAlerts\DispatchAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RegistrationAlerts extends Command
{
    protected $signature = 'registration-alerts {action=status : status|enable|pause|recover} {--retry-failed : Incluir falhas definitivas na recuperação}';

    protected $description = 'Controla o alerta interno opcional de cadastro público';

    public function handle(AlertConfiguration $configuration, AlertStore $store, DispatchAlert $dispatcher): int
    {
        $action = $this->argument('action');

        if ($action === 'pause') {
            $store->pause();
            $this->info('Alertas pausados; reservas antigas invalidadas. Aguarde envios em andamento.');

            return self::SUCCESS;
        }

        if ($action === 'status') {
            $control = DB::table('registration_alert_control')->where('id', 1)->firstOrFail();
            $this->line('Controle: '.($control->enabled ? 'habilitado' : 'pausado'));
            $this->line('Configuração: '.($configuration->problem() ?? 'válida'));
            $this->table(['Estado', 'Quantidade', 'Evento mais antigo'], DB::table('registration_alerts')
                ->selectRaw('status, count(*) as total, min(occurred_at) as oldest')->groupBy('status')
                ->get()->map(fn ($row): array => [$row->status, $row->total, $row->oldest])->all());

            return self::SUCCESS;
        }

        if (! in_array($action, ['enable', 'recover'], true)) {
            $this->error('Ação inválida. Use status, enable, pause ou recover.');

            return self::FAILURE;
        }

        if (($problem = $configuration->problem()) !== null) {
            $this->error('Configuração inválida: '.$problem);

            return self::FAILURE;
        }

        if ($action === 'enable') {
            $store->enable();
            $this->info('Habilitado para novos cadastros. Pendências exigem recover explícito.');

            return self::SUCCESS;
        }

        if (! DB::table('registration_alert_control')->where('id', 1)->value('enabled')) {
            $this->error('Controle pausado. Habilite antes de recuperar.');

            return self::FAILURE;
        }

        $count = 0;
        DB::table('registration_alerts')->where('status', '!=', 'sent')->orderBy('id')
            ->chunkById(100, function ($alerts) use ($dispatcher, &$count): void {
                foreach ($alerts as $alert) {
                    $count += (int) $dispatcher->dispatch($alert->id, (bool) $this->option('retry-failed'));
                }
            });
        $this->info("Reservas enfileiradas: {$count}. Consulte status e logs para pendências restantes.");

        return self::SUCCESS;
    }
}
