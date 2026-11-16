<?php

namespace App\Actions\Workspaces;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\TaskPriority;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fills an EMPTY workspace with realistic sample leads, tasks and activity so
 * a new account has something to explore. Idempotent: does nothing if the
 * workspace already has leads. Runs through the normal tenant models, so
 * everything is scoped to $workspace.
 */
class LoadSampleData
{
    /**
     * name, company, source, status, service, value, days ago
     *
     * @var list<array{0: string, 1: string|null, 2: LeadSource, 3: LeadStatus, 4: string, 5: int, 6: int}>
     */
    private const LEADS = [
        ['Sophie Turner', 'Turner & Co Accountants', LeadSource::Website, LeadStatus::New, 'Website redesign', 6500, 1],
        ['James Okafor', 'Okafor Plumbing', LeadSource::GoogleAds, LeadStatus::New, 'Local SEO', 1800, 2],
        ['Priya Shah', 'Bloom Florists', LeadSource::SocialMedia, LeadStatus::Contacted, 'Social media management', 1200, 4],
        ['Daniel Brooks', 'Brooks Roofing', LeadSource::Referral, LeadStatus::Contacted, 'Google Ads campaign', 3000, 6],
        ['Aisha Rahman', 'Northside Dental', LeadSource::Website, LeadStatus::Qualified, 'Website and booking system', 9500, 9],
        ['Tom Fischer', 'Fischer HVAC', LeadSource::Phone, LeadStatus::Qualified, 'SEO and content', 4200, 11],
        ['Elena Petrova', 'Petrova Law', LeadSource::Email, LeadStatus::QuotationSent, 'Brand refresh', 7800, 14],
        ['Marcus Lee', 'Lee Fitness Studio', LeadSource::Referral, LeadStatus::QuotationSent, 'Website redesign', 5400, 16],
        ['Hannah Clarke', 'Clarke Interiors', LeadSource::Website, LeadStatus::Negotiation, 'E-commerce website', 12500, 20],
        ['Omar Haddad', 'Haddad Electrical', LeadSource::GoogleAds, LeadStatus::Won, 'Google Ads management', 2400, 24],
        ['Grace Kim', 'Kim Physiotherapy', LeadSource::WalkIn, LeadStatus::Won, 'Website and local SEO', 6800, 27],
        ['Luca Romano', null, LeadSource::Other, LeadStatus::Lost, 'Logo design', 600, 29],
    ];

    /**
     * lead index, title, due in days (negative = overdue), priority, completed
     *
     * @var list<array{0: int, 1: string, 2: int, 3: TaskPriority, 4: bool}>
     */
    private const TASKS = [
        [0, 'Call Sophie to discuss requirements', 0, TaskPriority::High, false],
        [1, 'Send local SEO audit to James', 1, TaskPriority::Medium, false],
        [3, 'Follow up on Google Ads budget', -2, TaskPriority::High, false],
        [4, 'Prepare booking-system proposal', 2, TaskPriority::High, false],
        [6, 'Chase quotation response', -1, TaskPriority::Medium, false],
        [7, 'Book discovery meeting', 4, TaskPriority::Low, false],
        [8, 'Agree final scope and payment terms', 0, TaskPriority::High, false],
        [9, 'Send onboarding pack', -5, TaskPriority::Medium, true],
        [10, 'Kick-off call', 6, TaskPriority::Low, false],
    ];

    public function __construct(private WorkspaceContext $context) {}

    /**
     * @return bool whether sample data was added
     */
    public function handle(Workspace $workspace, ?User $owner = null): bool
    {
        return $this->context->runAs($workspace, fn (): bool => DB::transaction(function () use ($owner): bool {
            if (Lead::query()->exists()) {
                return false;
            }

            $leads = [];

            foreach (self::LEADS as [$name, $company, $source, $status, $service, $value, $daysAgo]) {
                $createdAt = now()->subDays($daysAgo)->setTime(9 + $daysAgo % 8, 15);

                $lead = Lead::create([
                    'name' => $name,
                    'company' => $company,
                    'email' => strtolower(str_replace(' ', '.', $name)).'@example.com',
                    'phone' => '+44 20 7946 0'.str_pad((string) (100 + $daysAgo * 7), 3, '0', STR_PAD_LEFT),
                    'source' => $source,
                    'status' => LeadStatus::New,
                    'service' => $service,
                    'estimated_value' => $value,
                    'assigned_to' => $owner?->id,
                ]);

                // Walk the lead through the pipeline so it has a realistic history.
                foreach ($this->pathTo($status) as $step) {
                    $lead->update(['status' => $step]);
                }

                if ($status === LeadStatus::QuotationSent || $status === LeadStatus::Negotiation) {
                    $lead->recordActivity(ActivityType::Note, 'Discussed the proposal on a call. Decision expected this week.');
                }

                $this->backdate($lead, $createdAt);
                $leads[] = $lead;
            }

            foreach (self::TASKS as [$index, $title, $dueIn, $priority, $completed]) {
                $task = Task::create([
                    'title' => $title,
                    'lead_id' => $leads[$index]->id,
                    'due_date' => Task::localToday()->addDays($dueIn)->toDateString(),
                    'priority' => $priority,
                    'assigned_to' => $owner?->id,
                ]);

                if ($completed) {
                    $task->complete();
                }
            }

            return true;
        }));
    }

    /**
     * @return list<LeadStatus>
     */
    private function pathTo(LeadStatus $target): array
    {
        if ($target === LeadStatus::Lost) {
            return [LeadStatus::Contacted, LeadStatus::Lost];
        }

        $path = [];
        foreach ([LeadStatus::Contacted, LeadStatus::Qualified, LeadStatus::QuotationSent, LeadStatus::Negotiation, LeadStatus::Won] as $step) {
            if ($target === LeadStatus::New) {
                break;
            }
            $path[] = $step;
            if ($step === $target) {
                break;
            }
        }

        return $path;
    }

    /**
     * Spread the lead's history between its creation date and now.
     */
    private function backdate(Lead $lead, \DateTimeInterface $createdAt): void
    {
        $lead->timestamps = false;
        $lead->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

        $activities = $lead->activities()->orderBy('id')->get();
        $span = max(1, now()->diffInMinutes($createdAt, true));
        $step = (int) floor($span / max(1, $activities->count()));

        foreach ($activities->values() as $i => $activity) {
            $at = CarbonImmutable::instance($createdAt)->addMinutes($i * $step);
            $activity->timestamps = false;
            $activity->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        }
    }
}
