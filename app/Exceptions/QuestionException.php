<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class QuestionException extends Exception
{
    protected $questionId;
    protected $userId;
    protected $reason;

    public const REASONS = [
        'already_answered' => 'Ya has respondido esta pregunta',
        'question_expired' => 'La pregunta ha expirado',
        'question_locked' => 'La pregunta está bloqueada para modificaciones',
        'invalid_answer' => 'Respuesta inválida',
        'question_not_found' => 'Pregunta no encontrada',
        'insufficient_permissions' => 'No tienes permisos para esta acción'
    ];

    public function __construct(
        string $message = "",
        int $questionId = null,
        int $userId = null,
        string $reason = null,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        $this->questionId = $questionId;
        $this->userId = $userId;
        $this->reason = $reason;

        if (empty($message) && $reason && isset(self::REASONS[$reason])) {
            $message = self::REASONS[$reason];
        }

        parent::__construct($message, $code, $previous);
    }

    public function getQuestionId(): ?int
    {
        return $this->questionId;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * Codigos HTTP del contrato C5; el resto de motivos sigue con 400.
     */
    public const STATUS = [
        'not_member' => 403,
        'invalid_option' => 422,
        'already_answered' => 409,
        'question_closed' => 423,
    ];

    public function render(Request $request): Response
    {
        if ($request->expectsJson()) {
            // C5: { "error": "codigo", "message": "texto traducido" }
            return response()->json([
                'error' => $this->reason ?? 'question_error',
                'message' => $this->getMessage(),
            ], self::STATUS[$this->reason] ?? 400);
        }

        return back()->with('error', $this->getMessage());
    }
}
