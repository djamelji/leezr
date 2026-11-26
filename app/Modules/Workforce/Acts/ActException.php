<?php

namespace App\Modules\Workforce\Acts;

/** A refused act operation : readable message + the field / reason code (422). */
class ActException extends \DomainException
{
    public function __construct(string $message, public string $field = 'act')
    {
        parent::__construct($message);
    }
}
