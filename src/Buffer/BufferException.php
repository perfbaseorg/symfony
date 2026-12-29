<?php

declare(strict_types=1);

namespace Perfbase\Symfony\Buffer;

/**
 * A failure of the buffer whose message is safe to log: it holds nothing of a
 * trace.
 */
class BufferException extends \RuntimeException
{
}
