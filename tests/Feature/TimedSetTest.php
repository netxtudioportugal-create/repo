<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\PracticeSession;
use App\Services\PracticeService;
use App\Support\Duration;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

/** Timed set in the proportion of the current RBT exam: 85 questions in 90 minutes. */
class TimedSetTest extends TestCase
{
    public function test_total_time_follows_85_questions_in_90_minutes(): void
    {
        $expected = [10 => '10:35', 25 => '26:28', 50 => '52:56', 75 => '79:25', 85 => '90:00', 1 => '1:04', 43 => '45:32'];

        foreach ($expected as $n => $clock) {
            $s = PracticeService::timedSeconds($n);
            $this->assertSame($clock, sprintf('%d:%02d', intdiv($s, 60), $s % 60), "{$n} questions");
        }
    }

    public function test_only_the_warnings_that_fit_in_the_set(): void
    {
        $this->assertSame([15, 5, 1], PracticeService::timedWarnings(PracticeService::timedSeconds(25)));
        $this->assertSame([5, 1], PracticeService::timedWarnings(PracticeService::timedSeconds(10)));
        $this->assertSame([1], PracticeService::timedWarnings(PracticeService::timedSeconds(3)));
        $this->assertSame([1], PracticeService::timedWarnings(PracticeService::timedSeconds(1))); // 1:04
        $this->assertSame([], PracticeService::timedWarnings(60));
    }

    public function test_durations_in_words_with_the_right_plurals(): void
    {
        $cases = [
            'en-US' => [635 => '10 minutes and 35 seconds', 5400 => '90 minutes', 60 => '1 minute', 61 => '1 minute and 1 second'],
            'pt-BR' => [635 => '10 minutos e 35 segundos', 1588 => '26 minutos e 28 segundos'],
            'es-419' => [3176 => '52 minutos y 56 segundos'],
            'uk-UA' => [635 => '10 хвилин і 35 секунд', 1588 => '26 хвилин і 28 секунд', 3176 => '52 хвилини і 56 секунд', 4765 => '79 хвилин і 25 секунд', 5400 => '90 хвилин', 1261 => '21 хвилину і 1 секунду', 64 => '1 хвилину і 4 секунди'],
            'ru-UA' => [635 => '10 минут и 35 секунд', 1588 => '26 минут и 28 секунд', 3176 => '52 минуты и 56 секунд', 4765 => '79 минут и 25 секунд', 1261 => '21 минуту и 1 секунду', 64 => '1 минуту и 4 секунды'],
        ];
        foreach ($cases as $locale => $map) {
            App::setLocale($locale);
            foreach ($map as $seconds => $words) {
                $this->assertSame($words, Duration::words($seconds), "{$locale} {$seconds}");
            }
        }

        // "Time left" uses the nominative in uk-UA and ru-UA.
        App::setLocale('uk-UA');
        $this->assertSame(['15 хвилин', '5 хвилин', '1 хвилина'], [Duration::words(900, 'left'), Duration::words(300, 'left'), Duration::words(60, 'left')]);
        App::setLocale('ru-UA');
        $this->assertSame(['15 минут', '5 минут', '1 минута'], [Duration::words(900, 'left'), Duration::words(300, 'left'), Duration::words(60, 'left')]);
    }

    private function released(int $n): void
    {
        $this->seedBank();
        Item::query()->update(['status' => 'draft']);
        Item::where('code', 'like', '_-0_-00%')->orderBy('code')->limit($n)->update(['status' => 'released']);
    }

    public function test_home_screen_states_the_new_time_without_a_pace_comparison(): void
    {
        $this->released(10);
        $this->learner();

        $this->get('/')->assertSee('Answer 10 items in 10 minutes and 35 seconds.')->assertDontSee('For comparison');
        foreach (['uk-UA' => 'Виконайте 10 завдань за 10 хвилин і 35 секунд.', 'ru-UA' => 'Выполните 10 заданий за 10 минут и 35 секунд.', 'pt-BR' => 'Responda 10 itens em 10 minutos e 35 segundos.'] as $locale => $text) {
            $this->post(route('locale'), ['locale' => $locale]);
            $this->get('/')->assertSee($text)->assertDontSeeText('85');
        }
    }

    public function test_one_timer_for_the_attempt_warnings_and_auto_submit_at_zero(): void
    {
        $this->released(10);
        $this->learner();
        $this->post(route('practice.timed'));
        $session = PracticeSession::sole();
        $this->assertSame(635, (int) round($session->started_at->diffInSeconds($session->ends_at)));

        $page = $this->get(route('practice.question', [$session, 1]));
        $page->assertSee('data-warnings', false)->assertSee('Time left: 5 minutes.', false)->assertSee('Time left: 1 minute.', false)
            ->assertDontSee('15 minutes');
        $this->assertStringContainsString('id="timeWarning" role="alert"  hidden', $page->getContent());

        // Reviewing answers (moving back and forth) runs on the same timer.
        $this->post(route('practice.answer', [$session, 1]), ['action' => 'next', 'option' => 'A']);
        $this->travel(331)->seconds(); // 304 s left
        $this->post(route('practice.answer', [$session, 2]), ['action' => 'prev', 'option' => 'B']);
        $this->travel(10)->seconds(); // 294 s left: inside the 5-minute warning
        $this->get(route('practice.question', [$session, 1]))->assertSee('<p class="pending" id="timeWarning" role="alert" >Time left: 5 minutes.</p>', false);
        $this->travel(240)->seconds(); // 54 s left
        $this->get(route('practice.question', [$session, 1]))->assertSee('>Time left: 1 minute.</p>', false);

        // At zero the attempt closes and is submitted, even without another answer.
        $this->travel(60)->seconds();
        $this->get(route('practice.question', [$session, 1]))->assertRedirect(route('practice.results', $session));
        $this->assertNotNull($session->fresh()->finished_at);
        $this->assertSame(2, $session->sessionItems()->whereNotNull('selected_option')->count());
    }

    public function test_the_result_is_only_about_this_practice_activity(): void
    {
        $this->released(3);
        $this->learner();
        $this->post(route('practice.timed'));
        $session = PracticeSession::sole();
        $this->post(route('practice.finish', $session));

        $content = $this->get(route('practice.results', $session))->assertSee('It does not measure competence, predict your exam result')->getContent();
        foreach (['pass', 'ready', 'readiness', 'likely', 'competent'] as $word) {
            $this->assertDoesNotMatchRegularExpression('/\\b'.$word.'\\b/i', strip_tags(preg_replace('/It does not measure competence[^<]*/', '', $content)), $word);
        }
    }
}
