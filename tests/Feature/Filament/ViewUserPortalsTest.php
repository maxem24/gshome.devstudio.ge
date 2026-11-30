<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ViewUserPortalsTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->teamLead()->create();
        $this->agent = User::factory()->agent($this->lead)->create();
        PortalAccount::factory()->for($this->agent)->status(PortalAccountStatus::Ok)->create(['login' => 'nino@example.ge', 'password' => 's3cret-pass', 'checked_at' => now()]);
        PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->status(PortalAccountStatus::AuthFailed)->create(['login' => 'ss@example.ge', 'password' => 's3cret-pass']);
    }

    private function clear(string $portal): TestAction
    {
        return TestAction::make('clearPortal_'.$portal)->schemaComponent('portal-actions', schema: 'content');
    }

    private function page(): Testable
    {
        return Livewire::test(ViewUser::class, ['record' => $this->agent->getRouteKey()]);
    }

    public function test_owner_sees_logins_and_statuses_but_never_the_password(): void
    {
        $this->actingAs(User::factory()->owner()->create());

        $this->page()
            ->assertSee(__('gshome.portals.staff.section'))
            ->assertSee('nino@example.ge')
            ->assertSee('ss@example.ge')
            ->assertSee(__('gshome.portals.account_status.ok'))
            ->assertSee(__('gshome.portals.account_status.auth_failed_reenter'))
            ->assertDontSee('s3cret-pass')
            ->assertDontSeeHtml('s3cret-pass');
    }

    public function test_owner_sees_missing_gshome_number_not_portal_problem(): void
    {
        $this->actingAs(User::factory()->owner()->create());
        PortalAccount::query()->where('user_id', $this->agent->id)->where('portal', Portal::SsGe)
            ->update(['status' => PortalAccountStatus::PhoneNotApproved->value]);

        $this->page()
            ->assertSee(__('gshome.portals.account_status.no_phone_in_gshome_staff'))
            ->assertDontSee(__('gshome.portals.account_status.phone_not_approved'));
    }

    public function test_owner_clears_account_with_confirmation(): void
    {
        $this->actingAs(User::factory()->owner()->create());

        $page = $this->page()
            ->assertActionVisible($this->clear('myhome'))
            ->mountAction($this->clear('myhome'));

        // Пока не подтвердили — учётка на месте.
        $this->assertNotNull(PortalAccount::query()->where('user_id', $this->agent->id)->where('portal', 'myhome')->first());

        $page->callMountedAction()->assertNotified(__('gshome.portals.staff.cleared'));

        $this->assertNull(PortalAccount::query()->where('user_id', $this->agent->id)->where('portal', 'myhome')->first());
        $this->assertNotNull(PortalAccount::query()->where('user_id', $this->agent->id)->where('portal', 'ssge')->first());
    }

    public function test_company_owner_sees_section_but_cannot_clear(): void
    {
        $this->actingAs(User::factory()->companyOwner($this->lead->company)->create());

        $this->page()
            ->assertSee('nino@example.ge')
            ->assertDontSee(__('gshome.portals.staff.clear'));
    }

    public function test_team_lead_does_not_see_section(): void
    {
        $this->actingAs($this->lead);

        $this->page()
            ->assertDontSee(__('gshome.portals.staff.section'))
            ->assertDontSee('nino@example.ge');
    }

    public function test_section_labels_in_every_language(): void
    {
        $this->actingAs(User::factory()->owner()->create());

        foreach (['ru', 'en', 'ka'] as $locale) {
            app()->setLocale($locale);
            $this->assertNotSame('gshome.portals.staff.section', __('gshome.portals.staff.section'));
            $this->page()->assertSee(__('gshome.portals.staff.section'))->assertSee(__('gshome.portals.staff.checked_at'));
        }
    }
}
