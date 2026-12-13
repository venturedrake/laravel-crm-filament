<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Fluent;

/**
 * Wraps Filament form-data arrays as Fluent objects so they satisfy the
 * `$request->property` access shape expected by the existing CRM services
 * (e.g. LeadService::create($request)).
 *
 * Per the plugin plan ("Open questions" #1, Option A): shape Filament form
 * output to match existing service signatures.
 */
final class FormPayload
{
    public static function wrap(array $data): Fluent
    {
        return new Fluent($data);
    }

    /**
     * Wrap form data as a real Request, for core services that call
     * `$request->input()` as well as `$request->property`. Core 2.7.8's
     * `OrganizationService::createFromRelated()` reads the address with
     * `input()`, which Fluent does not have: on a Fluent the call falls
     * through to `__call()`, returns the Fluent itself, and core's
     * `(string)` cast throws.
     */
    public static function request(array $data): Request
    {
        return Request::create('/', 'POST', $data);
    }
}
