<?php

namespace Tests\Feature\Access;

use App\Access\OrgAccess;
use App\Enums\UserStatus;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrgAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_chat_is_managed_by_owner_and_own_company_owner_only(): void
    {
        $company = Company::factory()->create();
        $lead = User::factory()->teamLead($company)->create();
        $owner = User::factory()->owner()->create();
        $own = User::factory()->companyOwner($company)->create();
        $foreign = User::factory()->companyOwner()->create();
        $agent = User::factory()->agent($lead)->create();

        $this->assertTrue(OrgAccess::canManageCompanyChat($owner, $company));
        $this->assertTrue(OrgAccess::canManageCompanyChat($own, $company));
        $this->assertFalse(OrgAccess::canManageCompanyChat($foreign, $company));
        $this->assertFalse(OrgAccess::canManageCompanyChat($lead, $company));
        $this->assertFalse(OrgAccess::canManageCompanyChat($agent, $company));
    }

    public function test_company_chat_not_managed_by_blocked_or_archived_company_people(): void
    {
        $company = Company::factory()->create();
        $own = User::factory()->companyOwner($company)->create();
        $owner = User::factory()->owner()->create();

        $own->forceFill(['status' => UserStatus::Blocked])->save();
        $this->assertFalse(OrgAccess::canManageCompanyChat($own->refresh(), $company));

        $own->forceFill(['status' => UserStatus::Active])->save();
        $company->forceFill(['archived_at' => now()])->save();
        $this->assertFalse(OrgAccess::canManageCompanyChat($own->refresh(), $company->refresh()));
        $this->assertFalse(OrgAccess::canManageCompanyChat($owner, $company));
    }

    public function test_unlink_telegram_is_self_or_owner(): void
    {
        $company = Company::factory()->create();
        $owner = User::factory()->owner()->create();
        $companyOwner = User::factory()->companyOwner($company)->create();
        $lead = User::factory()->teamLead($company)->create();

        $this->assertTrue(OrgAccess::canUnlinkTelegramOf($lead, $lead));
        $this->assertTrue(OrgAccess::canUnlinkTelegramOf($owner, $lead));
        $this->assertFalse(OrgAccess::canUnlinkTelegramOf($companyOwner, $lead));
        $this->assertFalse(OrgAccess::canUnlinkTelegramOf($lead, $companyOwner));
    }
}
