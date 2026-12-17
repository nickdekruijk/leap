<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

/**
 * A users module the project opens to other roles on purpose.
 */
class OpenUserResource extends OwnUserResource
{
    public function requiresFullAccess(): bool
    {
        return false;
    }
}
