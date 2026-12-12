<?php

declare(strict_types=1);

namespace App\Events;

use PersonalHub\Sdk\Correlation\CorrelationId;
use Tkotosz\CloudEventsOutbox\ExtensionProvider;

/** The request's correlation id as the `correlationid` extension of every recorded event. */
final class CorrelationIdExtension implements ExtensionProvider
{
    public function __construct(private readonly CorrelationId $correlationId)
    {
    }

    public function extensions(): array
    {
        return ['correlationid' => $this->correlationId->current()];
    }
}
