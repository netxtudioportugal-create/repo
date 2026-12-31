<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\StaffAccessChange;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Deactivate = remove access, keep the account and its history. */
class DeactivateStaffTest extends TestCase
{
    private const SHARED = ['admin@example.com', 'ipclearance@example.com', 'bcba@example.com', 'fairness@example.com', 'language_reviewer@example.com'];

    private User $romulo;

    private function accounts(): void
    {
        $this->romulo = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'r.oliveira@example.com']);
        foreach ([
            ['admin@example.com', 'Rômulo Oliveira', StaffRole::Admin],
            ['ipclearance@example.com', 'Americo Silva', StaffRole::Admin],
            ['bcba@example.com', 'Americo Silva', StaffRole::BcbaReviewer],
            ['fairness@example.com', 'Yamile Diaz Yut', StaffRole::FairnessReviewer],
            ['language_reviewer@example.com', 'Yevheniia Lobas', StaffRole::LanguageReviewer],
        ] as [$email, $name, $role]) {
            User::factory()->role($role)->create(['email' => $email, 'name' => $name]);
        }
    }

    private function deactivateShared(): void
    {
        $this->artisan('staff:deactivate', ['emails' => self::SHARED, '--by' => 'r.oliveira@example.com', '--reason' => 'Shared accounts replaced by individual accounts.'])
            ->expectsOutputToContain('5 account(s) deactivated by Rômulo Oliveira')
            ->assertSuccessful();
    }

    public function test_accounts_and_history_are_kept_and_access_is_gone(): void
    {
        $this->seedBank();
        $this->accounts();
        $item = Item::where('code', 'A-01-001')->first();
        $entry = app(ItemWorkflow::class)->recordIpClearance($item, User::where('email', 'ipclearance@example.com')->sole(), 'cleared', 'IP form, line A-01-001');

        $this->artisan('staff:deactivate', ['emails' => self::SHARED, '--by' => 'r.oliveira@example.com', '--reason' => 'x', '--dry-run' => true])
            ->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, StaffAccessChange::count());

        $this->deactivateShared();

        $this->assertSame(6, User::count());
        foreach (self::SHARED as $email) {
            $this->assertFalse(User::where('email', $email)->sole()->isActive(), $email);
        }
        $this->assertTrue($this->romulo->fresh()->isActive());
        $kept = IpClearance::find($entry->id);
        $this->assertSame([User::where('email', 'ipclearance@example.com')->value('id'), 'Americo Silva'], [$kept->recorded_by, $kept->decided_by_name]);
        $this->assertSame(5, StaffAccessChange::where('action', 'deactivated')->where('done_by_name', 'Rômulo Oliveira')->count());

        // A second run leaves them as they are and logs nothing new.
        $this->artisan('staff:deactivate', ['emails' => ['bcba@example.com'], '--by' => 'r.oliveira@example.com', '--reason' => 'Again.'])
            ->expectsOutputToContain('0 account(s) deactivated')->assertSuccessful();
        $this->assertSame(5, StaffAccessChange::count());
    }

    public function test_a_deactivated_account_cannot_sign_in_or_act(): void
    {
        $this->seedBank();
        $this->accounts();
        $bcba = User::where('email', 'bcba@example.com')->sole();
        $this->actingAs($bcba)->get(route('staff.items.index'))->assertOk();

        $this->deactivateShared();
        $bcba->refresh();

        // An open session is ended.
        $this->actingAs($bcba)->get(route('staff.items.index'))->assertRedirect(route('staff.login'));
        $this->assertGuest();

        // Sign-in is refused like a wrong password.
        $this->post(route('staff.login'), ['email' => 'bcba@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Commands refuse it too.
        $this->assertFalse($bcba->hasRole('bcba_reviewer'));
        $ip = User::where('email', 'ipclearance@example.com')->sole();
        $this->expectException(AuthorizationException::class);
        app(ItemWorkflow::class)->recordIpClearance(Item::where('code', 'A-01-001')->first(), $ip, 'cleared', 'IP form');
    }

    public function test_only_an_active_admin_with_a_name_and_a_reason_and_never_itself(): void
    {
        $this->accounts();

        $this->artisan('staff:deactivate', ['emails' => ['bcba@example.com'], '--by' => 'fairness@example.com', '--reason' => 'x'])->assertFailed();
        $this->artisan('staff:deactivate', ['emails' => ['bcba@example.com'], '--by' => 'r.oliveira@example.com', '--reason' => ' '])->assertFailed();
        $this->artisan('staff:deactivate', ['emails' => ['bcba@example.com', 'r.oliveira@example.com'], '--by' => 'r.oliveira@example.com', '--reason' => 'x'])->assertFailed();
        $this->artisan('staff:deactivate', ['emails' => ['bcba@example.com', 'nobody@example.com'], '--by' => 'r.oliveira@example.com', '--reason' => 'x'])->assertFailed();
        $this->assertTrue(User::where('email', 'bcba@example.com')->sole()->isActive());

        $this->deactivateShared();
        // A deactivated admin can no longer change access.
        $this->artisan('staff:reactivate', ['email' => 'bcba@example.com', '--by' => 'admin@example.com', '--reason' => 'x'])->assertFailed();
        $this->assertSame(5, StaffAccessChange::count());
    }

    public function test_reactivation_is_logged_and_the_log_is_final(): void
    {
        $this->accounts();
        $this->deactivateShared();

        $this->artisan('staff:reactivate', ['email' => 'fairness@example.com', '--by' => 'r.oliveira@example.com', '--reason' => 'Used only by Yamile Diaz Yut.'])
            ->assertSuccessful();
        $this->assertTrue(User::where('email', 'fairness@example.com')->sole()->isActive());
        $this->assertSame(['deactivated', 'reactivated'], StaffAccessChange::where('user_email', 'fairness@example.com')->orderBy('id')->pluck('action')->all());

        $this->assertSame(0, Artisan::call('staff:list'));
        $output = Artisan::output();
        foreach (['deactivated 20', 'Access changes', 'Shared accounts replaced by individual accounts.', 'Used only by Yamile Diaz Yut.'] as $text) {
            $this->assertStringContainsString($text, $output);
        }

        $id = StaffAccessChange::value('id');
        foreach ([
            fn () => DB::table('staff_access_changes')->where('id', $id)->update(['reason' => 'changed']),
            fn () => DB::table('staff_access_changes')->where('id', $id)->delete(),
        ] as $statement) {
            try {
                DB::transaction($statement);
                $this->fail('The access log must not change.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
