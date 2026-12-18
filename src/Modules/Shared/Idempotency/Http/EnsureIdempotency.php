<?php

declare(strict_types=1);

namespace Modules\Shared\Idempotency\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Shared\Idempotency\Claim;
use Modules\Shared\Idempotency\IdempotencyKeyStore;
use Modules\Shared\Idempotency\RequestFingerprint;
use Modules\Shared\Idempotency\StoredResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Optional "Idempotency-Key" header, as in the IETF draft and Stripe:
 * a retried request with the same key gets the first response replayed
 * instead of running twice.
 *
 *  - no header                 -> runs normally
 *  - malformed key             -> 400
 *  - same key, still running   -> 409 + Retry-After
 *  - same key, other request   -> 422
 *  - same key, finished        -> stored response + "Idempotent-Replayed: true"
 *  - 5xx responses are not stored, so the client can retry them
 */
final readonly class EnsureIdempotency
{
    public const string HEADER = 'Idempotency-Key';

    public const int MAX_KEY_LENGTH = 255;

    /** Response headers worth replaying. */
    private const array KEPT_HEADERS = ['Content-Type', 'Location', 'Retry-After'];

    public function __construct(
        private IdempotencyKeyStore $store,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has(self::HEADER)) {
            return $next($request);
        }

        $key = (string) $request->headers->get(self::HEADER);

        if (! self::isValidKey($key)) {
            return $this->problem(
                'The Idempotency-Key header must be 1-'.self::MAX_KEY_LENGTH.' printable ASCII characters.',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $scope = RequestFingerprint::scope($request);
        [$claim, $stored] = $this->store->claim($scope, $key, RequestFingerprint::hash($request));

        return match ($claim) {
            Claim::Completed => $this->replay($stored),
            Claim::InProgress => $this->problem('A request with this Idempotency-Key is still in progress.', Response::HTTP_CONFLICT)
                ->header('Retry-After', '1'),
            Claim::Mismatch => $this->problem('This Idempotency-Key was already used for a different request.', Response::HTTP_UNPROCESSABLE_ENTITY),
            Claim::Acquired => $this->run($request, $next, $scope, $key),
        };
    }

    public static function isValidKey(string $key): bool
    {
        return $key !== ''
            && strlen($key) <= self::MAX_KEY_LENGTH
            && preg_match('/\A[\x21-\x7E]+\z/', $key) === 1;
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function run(Request $request, Closure $next, string $scope, string $key): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->store->release($scope, $key);

            throw $exception;
        }

        if ($response->getStatusCode() >= 500) {
            $this->store->release($scope, $key);

            return $response;
        }

        $headers = [];
        foreach (self::KEPT_HEADERS as $name) {
            if ($response->headers->has($name)) {
                $headers[$name] = (string) $response->headers->get($name);
            }
        }

        $this->store->complete($scope, $key, new StoredResponse(
            $response->getStatusCode(),
            $headers,
            (string) $response->getContent(),
        ));

        return $response;
    }

    private function replay(?StoredResponse $stored): Response
    {
        assert($stored !== null);

        return new Response($stored->body, $stored->status, [...$stored->headers, 'Idempotent-Replayed' => 'true']);
    }

    private function problem(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
