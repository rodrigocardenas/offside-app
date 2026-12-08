<?php

$autoJoinGroupId = env('AUTO_JOIN_GROUP_ID', 83);

return [

    /*
    |--------------------------------------------------------------------------
    | Grupo oficial con auto-union
    |--------------------------------------------------------------------------
    |
    | Un usuario que no es miembro y visita este grupo (groups.show) queda unido
    | automaticamente. Por defecto 83, el grupo oficial en produccion.
    | AUTO_JOIN_GROUP_ID=null (o vacio) desactiva la auto-union.
    |
    */

    'auto_join_group_id' => ($autoJoinGroupId === null || $autoJoinGroupId === '') ? null : (int) $autoJoinGroupId,

];
