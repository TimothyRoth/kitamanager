<?php

namespace App\Service;

/**
 * Thrown when no image can be made of an uploaded document. The message is
 * user-facing (German) and safe to display verbatim.
 */
class DocumentConversionException extends \RuntimeException
{
}
