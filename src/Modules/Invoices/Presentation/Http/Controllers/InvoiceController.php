<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\Commands\CreateInvoiceHandler;
use Modules\Invoices\Application\Commands\SendInvoiceCommand;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Application\Queries\GetInvoiceHandler;
use Modules\Invoices\Application\Queries\GetInvoiceQuery;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Presentation\Http\Requests\CreateInvoiceRequest;
use Modules\Invoices\Presentation\Http\Resources\InvoiceResource;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thin: HTTP in -> command/query -> HTTP out. No business rules here.
 */
final readonly class InvoiceController
{
    public function store(CreateInvoiceRequest $request, CreateInvoiceHandler $handler): JsonResponse
    {
        return $this->respond(function () use ($request, $handler): JsonResponse {
            $invoice = $handler->handle($request->toCommand());

            return (new InvoiceResource($invoice))
                ->response()
                ->setStatusCode(Response::HTTP_CREATED)
                ->header('Location', route('invoices.show', ['invoice' => $invoice->id]));
        });
    }

    public function show(string $invoice, GetInvoiceHandler $handler): JsonResponse
    {
        return $this->respond(
            fn (): JsonResponse => (new InvoiceResource($handler->handle(new GetInvoiceQuery($invoice))))->response(),
        );
    }

    /**
     * 202: a send was started; delivery is confirmed later by webhook (and retried if needed).
     * 200: a send had already started, so nothing new happened (idempotent repeat).
     */
    public function send(string $invoice, SendInvoiceHandler $handler): JsonResponse
    {
        return $this->respond(function () use ($invoice, $handler): JsonResponse {
            $result = $handler->handle(new SendInvoiceCommand($invoice));

            return (new InvoiceResource($result->invoice))
                ->response()
                ->setStatusCode($result->newlySent ? Response::HTTP_ACCEPTED : Response::HTTP_OK);
        });
    }

    /**
     * Domain outcomes -> HTTP status codes. Anything else is a real error (500).
     *
     * @param  Closure(): JsonResponse  $action
     */
    private function respond(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (InvoiceNotFound $exception) {
            return $this->error($exception->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (InvalidStatusTransition $exception) {
            return $this->error($exception->getMessage(), Response::HTTP_CONFLICT);
        } catch (InvoiceNotReadyToSend|InvalidInvoiceData $exception) {
            return $this->error($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function error(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
