<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The admin "Export for IP review" button on the staff item list. */
class IpExportButtonTest extends TestCase
{
    private function seedInUse(): void
    {
        $this->seedBank();
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
    }

    public function test_admin_sees_the_button_and_downloads_the_43_items(): void
    {
        $this->seedInUse();
        $admin = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira']);

        $this->actingAs($admin)->get(route('staff.items.index'))->assertSee('Export for IP review')->assertSee('Download CSV');

        $response = $this->actingAs($admin)->get(route('staff.exports.ip-review', ['domains' => ['F', 'A', 'B', 'C']]));
        $response->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('X-Items-Exported', '43')
            ->assertHeader('X-Content-Hashes-Match', 'yes');
        $this->assertStringContainsString('attachment; filename="ip-review-FABC-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $csv = $response->getContent();
        $lines = array_map('str_getcsv', array_filter(explode("\n", $csv)));
        $this->assertStringStartsWith("\u{FEFF}item_code", $csv);
        $this->assertSame(43, collect($lines)->filter(fn ($l) => preg_match('/^[FABC]-\d\d-\d{3}/', $l[0] ?? ''))->count());

        $log = DB::table('ip_review_exports')->sole();
        $this->assertSame(['Rômulo Oliveira', 'web', 'F,A,B,C', 43, hash('sha256', $csv)], [$log->exported_by, $log->channel, $log->domains, (int) $log->item_count, $log->file_sha256]);
        $this->actingAs($admin)->get(route('staff.items.index'))->assertSee('Rômulo Oliveira (web), F,A,B,C, 43 items');
    }

    public function test_only_admin_can_export(): void
    {
        $this->seedInUse();

        foreach ([StaffRole::BcbaReviewer, StaffRole::FairnessReviewer, StaffRole::LanguageReviewer, StaffRole::Tester] as $role) {
            $user = User::factory()->role($role)->create();
            $this->actingAs($user)->get(route('staff.items.index'))->assertDontSee('Download CSV');
            $this->actingAs($user)->get(route('staff.exports.ip-review', ['domains' => ['F']]))->assertForbidden();
        }
        $viewer = User::factory()->role(StaffRole::Viewer)->create();
        $this->actingAs($viewer)->get(route('staff.exports.ip-review', ['domains' => ['F']]))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get(route('staff.exports.ip-review', ['domains' => ['F']]))->assertRedirect(route('staff.login'));

        $this->assertSame(0, DB::table('ip_review_exports')->count(), 'refused exports leave no file and no log');
    }

    public function test_a_domain_is_required(): void
    {
        $this->seedInUse();
        $admin = User::factory()->role(StaffRole::Admin)->create();

        $this->actingAs($admin)->get(route('staff.exports.ip-review'))->assertSessionHasErrors('domains');
        $this->actingAs($admin)->get(route('staff.exports.ip-review', ['domains' => ['C']]))->assertHeader('X-Items-Exported', '11');
    }
}
