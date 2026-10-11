<?php

namespace App\Policies;

use App\Models\CustomerOffering;
use App\Models\User;
use App\Support\AdminApiAuthorizer;
use App\Support\Capabilities;
use App\Support\CustomerOfferingKinds;
use App\Support\PermissionRegistry;

class CustomerOfferingPolicy
{
    public function viewAny(User $user): bool
    {
        return AdminApiAuthorizer::isActiveAdmin($user)
            && (
                PermissionRegistry::has($user, Capabilities::DEALS_VIEW)
                || PermissionRegistry::has($user, Capabilities::EVENTS_VIEW)
                || PermissionRegistry::has($user, Capabilities::DONATIONS_VIEW)
            );
    }

    public function view(User $user, CustomerOffering $offering): bool
    {
        return AdminApiAuthorizer::isActiveAdmin($user)
            && PermissionRegistry::has($user, CustomerOfferingKinds::viewCapability((string) $offering->kind));
    }

    public function create(User $user): bool
    {
        return AdminApiAuthorizer::isActiveAdmin($user)
            && (
                PermissionRegistry::has($user, Capabilities::DEALS_CREATE)
                || PermissionRegistry::has($user, Capabilities::EVENTS_CREATE)
                || PermissionRegistry::has($user, Capabilities::DONATIONS_CREATE)
            );
    }

    public function update(User $user, CustomerOffering $offering): bool
    {
        return AdminApiAuthorizer::isActiveAdmin($user)
            && PermissionRegistry::has($user, CustomerOfferingKinds::updateCapability((string) $offering->kind));
    }

    public function delete(User $user, CustomerOffering $offering): bool
    {
        return AdminApiAuthorizer::isActiveAdmin($user)
            && PermissionRegistry::has($user, CustomerOfferingKinds::deleteCapability((string) $offering->kind));
    }
}
