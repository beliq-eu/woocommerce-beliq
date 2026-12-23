<?php declare(strict_types=1);

namespace Beliq\Core\Exception;

/**
 * Raised when an order lacks a value the invoice needs, or holds one the invoice
 * cannot carry as it stands. The plugin puts no value of its own in its place:
 * the message names what is missing, and the order shows it.
 */
final class MissingOrderDataException extends \RuntimeException
{
}
