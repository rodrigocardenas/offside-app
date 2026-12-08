<?php

namespace App\Support;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Throwable;

/**
 * T48: tokens push caducados. Un envio que falla porque el token ya no existe (NotFound /
 * NotRegistered / UNREGISTERED) o no es un token valido (InvalidMessage por token) borra la
 * push_subscription. Red, cuota, credenciales y errores del servidor NUNCA borran.
 */
class PushTokenCleaner
{
    /** Errores transitorios o de configuracion: el token puede estar bien. */
    private const NEVER_DELETE = [
        AuthenticationError::class,
        QuotaExceeded::class,
        ServerError::class,
        ServerUnavailable::class,
        ApiConnectionFailed::class,
    ];

    public static function isInvalidTokenError(Throwable $e): bool
    {
        foreach (self::NEVER_DELETE as $class) {
            if ($e instanceof $class) {
                return false;
            }
        }

        if ($e instanceof NotFound) {
            return true;
        }

        $message = $e->getMessage();

        if (preg_match('/NotRegistered|UNREGISTERED|registration-token-not-registered/i', $message)) {
            return true;
        }

        // Mismo criterio que Kreait (SendReport::messageTargetWasInvalid): solo si el error habla del token.
        return $e instanceof InvalidMessage && preg_match('/((not.+valid)|invalid).+token/is', $message) === 1;
    }

    /**
     * Borra la suscripcion si el error es de token no valido. Devuelve true si se borro.
     */
    public static function handleSendFailure(Throwable $e, PushSubscription|string $subscriptionOrToken, array $context = []): bool
    {
        if (! self::isInvalidTokenError($e)) {
            return false;
        }

        $token = $subscriptionOrToken instanceof PushSubscription ? $subscriptionOrToken->device_token : $subscriptionOrToken;
        $deleted = $subscriptionOrToken instanceof PushSubscription
            ? (int) $subscriptionOrToken->delete()
            : self::deleteTokens([$token]);

        Log::info('Push: suscripcion borrada por token no valido', $context + [
            'reason' => class_basename($e),
            'token_preview' => substr((string) $token, 0, 20).'...',
            'deleted' => $deleted,
        ]);

        return $deleted > 0;
    }

    /**
     * @param  array<int, string>  $tokens
     */
    public static function deleteTokens(array $tokens): int
    {
        $tokens = array_values(array_filter($tokens));

        return $tokens === [] ? 0 : PushSubscription::whereIn('device_token', $tokens)->delete();
    }
}
