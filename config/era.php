<?php

return [
    /** Laravel converte true in un booleano. Un valore mancante o errato lascia attiva la versione classica. */
    'modern_for_renters' => env('ERA_MODERN_FOR_RENTERS', false) === true,
    'assignments_schedule_enabled' => (bool) env('ERA_ASSIGNMENTS_SCHEDULE_ENABLED', true),
];
