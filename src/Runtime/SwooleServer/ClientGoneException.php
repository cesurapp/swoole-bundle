<?php

namespace Cesurapp\SwooleBundle\Runtime\SwooleServer;

/**
 * A streamed response's client stopped taking it: thrown from the stream's output buffer to end its producer.
 *
 * @internal
 */
final class ClientGoneException extends \RuntimeException
{
}
