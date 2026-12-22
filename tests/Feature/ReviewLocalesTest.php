<?php

namespace Tests\Feature;

use App\Enums\LanguageStatus;
use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\User;
use App\Services\LanguageReview;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** A language reviewer account limited to some languages (Yevheniia Lobas: uk-UA, ru-UA). */
class ReviewLocalesTest extends TestCase
{
    /** An item whose current uk-UA, ru-UA and pt-BR records are made from its current master. */
    private function item(): Item
    {
        $item = Item::with('translations')->get()->first(function (Item $i) {
            $current = $i->currentTranslations();
            foreach (['uk-UA', 'ru-UA', 'pt-BR'] as $locale) {
                $t = $current->get($locale);
                if (! $t || $t->isStale() || $t->source_master_version !== $i->master_version) {
                    return false;
                }
            }

            return true;
        });
        $this->assertNotNull($item, 'The seeded bank needs an item with current uk-UA, ru-UA and pt-BR records.');

        return $item;
    }

    private function record(Item $item, string $locale): ItemTranslation
    {
        return $item->currentTranslations()->get($locale);
    }

    private function yevheniia(): User
    {
        $this->artisan('staff:create', ['email' => 'y.lobas@example.com', '--name' => 'Yevheniia Lobas', '--role' => 'language_reviewer', '--locales' => 'uk-UA, ru-UA', '--generate-password' => true])
            ->expectsOutputToContain('Reviews: uk-UA, ru-UA.')
            ->assertSuccessful();

        return User::where('email', 'y.lobas@example.com')->sole();
    }

    public function test_she_reviews_uk_ua_and_ru_ua_and_nothing_else(): void
    {
        $this->seedBank();
        $u = $this->yevheniia();
        $item = $this->item();
        $review = app(LanguageReview::class);

        $this->assertSame(['uk-UA', 'ru-UA'], $u->reviewLocales());
        foreach (['uk-UA', 'ru-UA'] as $locale) {
            $done = $review->decide($this->record($item, $locale), $u, LanguageStatus::InLanguageReview, 'Checking.');
            $this->assertSame([LanguageStatus::InLanguageReview, 'Yevheniia Lobas'], [$done->language_status, $done->language_reviewer], $locale);
        }

        $ptBr = $this->record($item, 'pt-BR');
        $before = $ptBr->language_status;
        try {
            $review->decide($ptBr, $u, LanguageStatus::Approved);
            $this->fail('A uk-UA / ru-UA reviewer must not review pt-BR.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('reviews only uk-UA, ru-UA, not pt-BR', $e->getMessage());
        }
        $this->assertSame($before, $ptBr->fresh()->language_status);

        $this->actingAs($u)->post(route('staff.items.language', $item), ['record' => $ptBr->id, 'language_status' => 'approved'])->assertForbidden();
    }

    public function test_the_item_page_shows_her_only_her_languages(): void
    {
        $this->seedBank();
        $u = $this->yevheniia();
        $item = $this->item();

        $page = $this->actingAs($u)->get(route('staff.items.show', $item->code))->assertOk()->getContent();
        foreach (['uk-UA' => true, 'ru-UA' => true, 'pt-BR' => false] as $locale => $shown) {
            $field = 'name="record" value="'.$this->record($item, $locale)->id.'"';
            $this->assertSame($shown, str_contains($page, $field), $locale);
        }
    }

    public function test_an_account_without_a_list_still_reviews_every_language(): void
    {
        $this->seedBank();
        $u = User::factory()->role(StaffRole::LanguageReviewer)->create(['name' => 'Ana Costa']);
        $item = $this->item();

        $this->assertNull($u->fresh()->reviewLocales());
        $done = app(LanguageReview::class)->decide($this->record($item, 'pt-BR'), $u->fresh(), LanguageStatus::InLanguageReview);
        $this->assertSame(LanguageStatus::InLanguageReview, $done->language_status);
    }

    public function test_locales_are_checked_and_kept_and_listed(): void
    {
        $this->yevheniia();

        $this->artisan('staff:create', ['email' => 'y.lobas@example.com', '--name' => 'Yevheniia Lobas', '--role' => 'language_reviewer', '--locales' => 'uk-UA,ru-RU', '--generate-password' => true])->assertFailed();
        $this->artisan('staff:create', ['email' => 'y.lobas@example.com', '--name' => 'Yevheniia Lobas', '--role' => 'language_reviewer', '--locales' => 'en-US', '--generate-password' => true])->assertFailed();
        $this->artisan('staff:create', ['email' => 'other@example.com', '--name' => 'Ana Costa', '--role' => 'bcba_reviewer', '--locales' => 'uk-UA', '--generate-password' => true])->assertFailed();
        $this->assertNull(User::where('email', 'other@example.com')->first());

        // Run again without --locales: the list is kept.
        $this->artisan('staff:create', ['email' => 'y.lobas@example.com', '--name' => 'Yevheniia Lobas', '--role' => 'language_reviewer', '--generate-password' => true])
            ->expectsOutputToContain('Reviews: uk-UA, ru-UA.')->assertSuccessful();

        $this->assertSame(0, Artisan::call('staff:list'));
        $this->assertStringContainsString('language_reviewer (uk-UA, ru-UA)', Artisan::output());
    }
}
