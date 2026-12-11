<?php

namespace App\Layout;

/**
 * Thrown for a layout that breaks a rule of the slide. The message is English
 * and meant for the log, not for the user.
 */
class InvalidLayoutException extends \InvalidArgumentException
{
}
