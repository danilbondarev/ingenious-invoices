<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\Exceptions\ConcurrentInvoiceUpdate;
use Modules\Invoices\Application\Exceptions\InvoiceDeliveryFailed;
use Modules\Invoices\Application\Exceptions\InvoiceNotFound;
use Modules\Invoices\Application\Services\CreateInvoice;
use Modules\Invoices\Application\Services\GetInvoice;
use Modules\Invoices\Application\Services\SendInvoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidCustomer;
use Modules\Invoices\Domain\Exceptions\InvalidProductLine;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceTotalOverflow;
use Modules\Invoices\Presentation\Http\Requests\CreateInvoiceRequest;
use Modules\Invoices\Presentation\Http\Resources\InvoiceResource;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Translates HTTP to use cases and back. Each action catches exactly the failures DESIGN.md §6
 * lists for it, so they are answered here and never reach (or get logged by) the framework's
 * exception handler. Anything else is a real error and becomes a 500.
 */
final readonly class InvoiceController
{
    public function __construct(
        private CreateInvoice $createInvoice,
        private GetInvoice $getInvoice,
        private SendInvoice $sendInvoice,
    ) {}

    public function store(CreateInvoiceRequest $request): JsonResponse
    {
        try {
            $invoice = $this->createInvoice->handle(
                $request->customerName(),
                $request->customerEmail(),
                $request->productLines(),
            );
        } catch (InvalidCustomer|InvalidProductLine|InvoiceTotalOverflow $e) {
            return self::failure($e);
        }

        return (new InvoiceResource($invoice))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED)
            ->header('Location', route('invoices.show', ['id' => $invoice->id()->toString()]));
    }

    public function show(string $id): JsonResponse
    {
        try {
            $found = $this->getInvoice->handle(Uuid::fromString($id));
        } catch (InvoiceNotFound $e) {
            return self::failure($e);
        }

        return (new InvoiceResource($found))->response();
    }

    public function send(string $id): JsonResponse
    {
        try {
            $sent = $this->sendInvoice->handle(Uuid::fromString($id));
        } catch (InvoiceNotFound|InvalidStatusTransition|ConcurrentInvoiceUpdate|InvoiceCannotBeSent|InvoiceDeliveryFailed $e) {
            return self::failure($e);
        }

        // 202: delivery is still pending. 200: delivery was already confirmed during the send.
        return (new InvoiceResource($sent))->response()->setStatusCode(
            $sent->status() === StatusEnum::SentToClient ? Response::HTTP_OK : Response::HTTP_ACCEPTED,
        );
    }

    /** The error column of DESIGN.md §6. */
    private static function failure(
        InvoiceNotFound|InvalidStatusTransition|ConcurrentInvoiceUpdate|InvoiceCannotBeSent|InvalidCustomer|InvalidProductLine|InvoiceTotalOverflow|InvoiceDeliveryFailed $e,
    ): JsonResponse {
        $status = match (true) {
            $e instanceof InvoiceNotFound => Response::HTTP_NOT_FOUND,
            $e instanceof InvalidStatusTransition,
            $e instanceof ConcurrentInvoiceUpdate => Response::HTTP_CONFLICT,
            $e instanceof InvoiceCannotBeSent,
            $e instanceof InvalidCustomer,
            $e instanceof InvalidProductLine,
            $e instanceof InvoiceTotalOverflow => Response::HTTP_UNPROCESSABLE_ENTITY,
            $e instanceof InvoiceDeliveryFailed => Response::HTTP_BAD_GATEWAY,
        };

        return new JsonResponse(['message' => $e->getMessage()], $status);
    }
}
