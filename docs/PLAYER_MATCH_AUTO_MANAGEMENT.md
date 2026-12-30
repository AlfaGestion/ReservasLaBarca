# Gestión automática de partidos abiertos

La funcionalidad se encuentra desactivada inicialmente. Cuando el administrador la habilite desde `Portal del administrador → Configuración del portal → Configuración de partidos`, el servidor debe ejecutar periódicamente:

```text
php spark matches:process-auto
```

Se recomienda una ejecución cada minuto mediante el programador de tareas del servidor. El comando usa la zona horaria configurada en `app/Config/App.php`, guarda estados e idempotencia en la base de datos y procesa también la cola de devoluciones individuales de Mercado Pago.

La cancelación automática no anula reservas respaldadas por una seña del organizador. En esos casos cancela el partido abierto, deja la reserva vigente y notifica para que el establecimiento decida manualmente.
