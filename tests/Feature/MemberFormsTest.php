<?php

namespace Tests\Feature;

use App\Enums\FuelType;
use App\Enums\OilLevelType;
use App\Filament\Pages\Tools;
use App\Filament\Resources\TrainingFundReports\Pages\ManageTrainingFundReports;
use App\Livewire\ExpensesPage;
use App\Livewire\LoginPage;
use App\Livewire\OilLogPage;
use App\Models\Aircraft;
use App\Models\Event;
use App\Models\GasStation;
use App\Models\User;
use App\Services\VereinsfliegerFuelPrices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class MemberFormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_guest_can_open_login_and_cannot_open_member_pages(): void
    {
        $this->get(route('login'))->assertOk()->assertSeeLivewire(LoginPage::class);

        foreach (['expenses', 'chat', 'department'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
    }

    public function test_member_pages_render_in_the_page_layout(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['home', 'expenses', 'chat', 'department', 'oil', 'oil.success', 'refueling', 'refueling.success'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('<!DOCTYPE html>', escape: false);
        }

        $event = Event::forceCreate(['title' => 'Test event']);

        $this->get(route('event', $event))->assertOk()->assertSee('Test event');
    }

    public function test_login_schema_validates_before_contacting_vereinsflieger(): void
    {
        Livewire::test(LoginPage::class)
            ->set('data.email', 'invalid')
            ->call('login')
            ->assertHasErrors(['data.email' => 'email', 'data.password' => 'required']);
    }

    public function test_admin_pages_render_with_panel_navigation_and_action_schemas(): void
    {
        $this->actingAs(User::factory()->create(['roles' => ['Intranet Admin']]));
        GasStation::create(['name' => 'Avgas', 'fuel_type' => FuelType::avgas, 'capacity' => 10000]);

        foreach (['', '/aircraft', '/departments', '/expenses', '/fi-settlements', '/gas-stations', '/refuelings', '/refuelings/create', '/tools', '/training-fund-reports'] as $path) {
            $this->get('/admin'.$path)->assertOk()->assertSee('Handbuch');
        }

        Livewire::test(Tools::class)
            ->mountAction('sendMattermostPasswordReset')
            ->assertActionMounted('sendMattermostPasswordReset')
            ->assertSchemaComponentExists('vf_member_id');

        Livewire::test(ManageTrainingFundReports::class)
            ->mountAction('calculate')
            ->assertActionMounted('calculate')
            ->assertSchemaComponentExists('month')
            ->assertSchemaComponentExists('overwrite');
    }

    public function test_price_board_computes_prices_and_tax_markers_once_per_render(): void
    {
        $this->mock(VereinsfliegerFuelPrices::class)
            ->shouldReceive('getPriceBoard')
            ->once()
            ->andReturn([
                'entries' => [['fuel' => 'Avgas', 'amount' => '2,50', 'vat_rate' => '19']],
                'fetched_at' => now()->timestamp,
                'stale' => false,
                'failed' => false,
            ]);

        Livewire::test('refueling-prices-page')
            ->assertSee('AVGAS')
            ->assertSee('2,50')
            ->assertSee('19 % MwSt.');
    }

    public function test_expense_schema_still_requires_receipts_and_confirmations(): void
    {
        Livewire::actingAs(User::factory()->create())
            ->test(ExpensesPage::class)
            ->call('store')
            ->assertHasErrors(['data.reason', 'data.files', 'data.is_paid', 'data.is_correct_address']);

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_oil_schema_saves_the_entry_and_redirects(): void
    {
        $user = User::factory()->create();
        $aircraft = Aircraft::factory()->create(['owned' => true, 'oil_level_type' => OilLevelType::absolute]);

        Livewire::actingAs($user)
            ->test(OilLogPage::class)
            ->set('data.aircraft_id', $aircraft->id)
            ->set('data.oil_level', 4.5)
            ->set('data.oil_refilled', 0.5)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('oil.success'));

        $this->assertDatabaseHas('oil_logs', [
            'user_id' => $user->id,
            'aircraft_id' => $aircraft->id,
            'registration' => $aircraft->registration,
            'pilot' => $user->name,
            'oil_level' => 4.5,
            'oil_refilled' => 0.5,
        ]);
    }
}
