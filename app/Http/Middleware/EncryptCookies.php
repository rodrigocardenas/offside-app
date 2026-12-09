<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\Middleware\EncryptCookies as Middleware;

class EncryptCookies extends Middleware
{
    /**
     * The names of the cookies that should not be encrypted.
     *
     * @var array<int, string>
     */
    protected $except = [
        // C12: token aleatorio; en BD solo su hash. Sin cifrar para que una rotacion de
        // APP_KEY no deje sin acceso a las cuentas "solo nombre" (ver UserDeviceService).
        'oc_device',
    ];
}
