<?php

namespace App\Message;

final class E2eMessage
{
    public function __construct(public readonly string $id)
    {
    }
}
