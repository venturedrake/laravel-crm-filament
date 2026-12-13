<?php

namespace VentureDrake\LaravelCrmFilament\Tests\Stubs;

use VentureDrake\LaravelCrm\Traits\HasCrmAddresses;
use VentureDrake\LaravelCrm\Traits\HasCrmPhones;

/**
 * A host user model with CRM phones and addresses, as `HasCrmAccess` gives
 * a real host's.
 */
class UserWithAddresses extends User
{
    use HasCrmAddresses;
    use HasCrmPhones;
}
