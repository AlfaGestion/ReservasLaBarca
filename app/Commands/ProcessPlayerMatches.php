<?php

namespace App\Commands;

use App\Libraries\PlayerMatchAutoManagementService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ProcessPlayerMatches extends BaseCommand
{
    protected $group = 'La Barca';
    protected $name = 'matches:process-auto';
    protected $description = 'Procesa avisos, completitud y cancelaciones automáticas de partidos abiertos.';
    protected $usage = 'matches:process-auto [limite]';
    protected $arguments = ['limite' => 'Cantidad máxima de partidos a revisar (opcional, por defecto 100).'];

    public function run(array $params)
    {
        $limit = 100;
        foreach ($params as $param) {
            if (is_numeric($param)) {
                $limit = max(1, min(250, (int) $param));
                break;
            }
        }

        try {
            $result = (new PlayerMatchAutoManagementService())->processPending($limit);
            CLI::write('Partidos revisados: ' . (int) ($result['checked'] ?? 0));
            CLI::write('Avisos enviados: ' . (int) ($result['warned'] ?? 0));
            CLI::write('Partidos completos: ' . (int) ($result['completed'] ?? 0));
            CLI::write('Partidos cancelados: ' . (int) ($result['cancelled'] ?? 0));
            CLI::write('Revisiones manuales requeridas: ' . (int) ($result['attention'] ?? 0));
            CLI::write('Devoluciones confirmadas: ' . (int) ($result['refunds'] ?? 0));
            return EXIT_SUCCESS;
        } catch (\Throwable $exception) {
            log_message('error', 'Proceso automático de partidos: ' . $exception->getMessage());
            CLI::error('No se pudo completar el proceso automático. Revisá los registros del servidor.');
            return EXIT_ERROR;
        }
    }
}
