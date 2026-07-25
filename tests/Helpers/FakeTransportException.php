<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class FakeTransportException extends RuntimeException implements ClientExceptionInterface
{
}
