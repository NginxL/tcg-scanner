<?php

declare(strict_types=1);

namespace App\Demo\Exception;

use Symfony\Component\HttpClient\Exception\TransportException;

final class OutboundRequestBlockedException extends TransportException
{
}
