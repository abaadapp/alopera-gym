<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The date rules' messages in Arabic say «اليوم» and «الآن», never «today» and «now», and name the fields in Arabic
 * (QA FIN-07, RCP-07, ADM-03); a class can't be set in the past, in the desk's own words (CLS-07).
 */
class ArabicDateMessagesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function message(array $data, array $rules): string
    {
        return (string) Validator::make($data, $rules)->errors()->first();
    }

    public function test_today_and_now_are_arabic_in_date_messages(): void
    {
        $future = now()->addDays(3)->toDateString();
        $past = now()->subDays(3)->toDateString();

        $before = $this->message(['date_of_birth' => $future], ['date_of_birth' => 'before:today']);
        $this->assertStringContainsString('اليوم', $before);
        $this->assertStringContainsString('تاريخ الميلاد', $before);
        $this->assertStringNotContainsString('today', $before);

        $issue = $this->message(['issue_date' => $future], ['issue_date' => 'before_or_equal:today']);
        $this->assertStringContainsString('تاريخ الإصدار', $issue);
        $this->assertStringContainsString('اليوم', $issue);
        $this->assertStringNotContainsString('today', $issue);

        $now = $this->message(['starts_at' => $past], ['starts_at' => 'after:now']);
        $this->assertStringContainsString('الآن', $now);
        $this->assertStringNotContainsString('now', $now);

        // A date compared with another field still names that field.
        $due = $this->message(['issue_date' => $future, 'due_date' => $past], ['due_date' => 'after_or_equal:issue_date']);
        $this->assertStringContainsString('تاريخ الاستحقاق', $due);
        $this->assertStringContainsString('تاريخ الإصدار', $due);

        // A real date stays as written.
        $this->assertStringContainsString('2030-01-01', $this->message(['due_date' => $past], ['due_date' => 'after:2030-01-01']));
    }

    public function test_fields_named_in_the_qa_reports_have_arabic_names(): void
    {
        $this->assertStringContainsString('مدة الصلاحية', $this->message(['valid_days' => 'x'], ['valid_days' => 'integer']));
        $this->assertStringNotContainsString('valid days', $this->message(['valid_days' => 'x'], ['valid_days' => 'integer']));
        $this->assertStringNotContainsString('issue date', $this->message(['issue_date' => 'x'], ['issue_date' => 'date']));
    }

    public function test_the_member_form_says_today_in_arabic(): void
    {
        $club = $this->club();
        $this->actingAs($this->owner($club))->post(route('club.members.store'), $this->healthForm() + ['full_name' => 'Noor', 'phone' => '91234567', 'date_of_birth' => now()->addYear()->toDateString()])
            ->assertSessionHasErrors('date_of_birth');
        $message = session('errors')->first('date_of_birth');
        $this->assertStringContainsString('اليوم', $message);
        $this->assertStringNotContainsString('today', $message);
    }

    public function test_a_class_in_the_past_is_refused_in_plain_arabic(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $this->actingAs($this->owner($club))->post(route('club.sessions.store'), [
            'program_id' => $program->id, 'starts_at' => now()->subHour()->format('Y-m-d H:i'), 'duration_minutes' => 60, 'capacity' => 10,
        ])->assertSessionHasErrors('starts_at');
        $this->assertSame('اختر موعدًا لم يمضِ بعد.', session('errors')->first('starts_at'));

        $session = $this->classSession($club, $program);
        $this->put(route('club.sessions.update', $session), ['capacity' => 10, 'starts_at' => now()->subHour()->format('Y-m-d H:i')])->assertSessionHasErrors('starts_at');
        $this->assertSame('اختر موعدًا لم يمضِ بعد.', session('errors')->first('starts_at'));
    }
}
