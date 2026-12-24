<?php

namespace App\Http\Controllers\Projects;

use App\Events\ProjectAlert;
use App\Models\AlertDelivery;
use App\Models\Project;
use App\Models\Team;
use App\Services\MemberMail;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AlertPreferencesController
{
    public function __construct(private MemberMail $mail) {}

    private function member(Request $request, int $project): object
    {
        return $this->mail->members()->where('m.user_id', $request->user()->id)
            ->where('p.id', $project)->firstOrFail();
    }

    public function legacy(Request $request)
    {
        $project = $this->mail->members()->where('m.user_id', $request->user()->id)
            ->when($request->has('project'), fn ($q) => $q->where('p.id', $request->integer('project')))
            ->orderByDesc('t.id')->first();
        abort_if(! $project && $request->has('project'), 404);

        return $project ? to_route('project.settings', ['current_team' => $project->team_slug, 'project' => $project->slug, 'tab' => 'alerts', 'section' => 'preferences'])
            : redirect('/dashboard');
    }

    public function data(Request $request, Project $project): array
    {
        $verified = $request->user()->hasVerifiedEmail();
        $member = $verified ? $this->member($request, $project->id) : null;
        $email = $request->user()->email;
        $latest = $member ? AlertDelivery::query()->email()->where('membership_id', $member->membership)
            ->where('project_id', $project->id)->where('recipient_hash', hash('sha256', strtolower(trim($email))))
            ->latest('id')->first(['status', 'category', 'created_at']) : null;
        $flags = $member ? $this->mail->flags($member) : array_fill_keys(array_keys($this->mail::TYPES), false);
        if ($member && $member->flags === null && ! config('laraowl.managed_mail')) {
            // Show the member's existing SMTP subscriptions until they save personal choices.
            $rules = $project->alertRules()->where('is_enabled', true)
                ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)
                    ->where('type', 'email')->where('integrations.is_enabled', true)])->get();
            foreach ($rules as $rule) {
                if (($rule->settings['email_enabled'] ?? true) && isset($flags[$rule->event_type]) &&
                    $rule->integrations->contains(fn ($i) => strcasecmp($i->data['email'] ?? '', $email) === 0)) {
                    $flags[$rule->event_type] = true;
                }
            }
            $issue = $flags['new_exception'] || $flags['high_latency'];
            $flags['regression'] = $flags['resolved'] = $flags['escalation'] = $issue;
            $flags['recovered'] = $flags['uptime_down'] || $flags['heartbeat_failed'];
        }

        return ['address' => $email, 'verified' => $verified, 'preview' => $this->mail->preview($email),
            'labels' => $this->mail::TYPES, 'flags' => $flags, 'latest' => $latest];
    }

    public function update(Request $request, Team $current_team, Project $project)
    {
        $member = $this->member($request, $project->id);
        $allowed = implode(',', array_keys($this->mail::TYPES));
        $data = $request->validate(['flags' => ['required', 'array:'.$allowed, 'required_array_keys:'.$allowed], 'flags.*' => 'boolean']);
        $this->mail->save($member, array_map('boolval', $data['flags']));

        return to_route('project.settings', ['current_team' => $current_team, 'project' => $project, 'tab' => 'alerts', 'section' => 'preferences']);
    }

    public function test(Request $request, Team $current_team, Project $project)
    {
        $member = $this->member($request, $project->id);
        if (! $this->mail->ready() && ! $this->mail->preview($member->email)) {
            return back()->withErrors(['email' => 'Email delivery is not configured.']);
        }
        $this->mail->enqueue($member, new ProjectAlert($project->id, 'test', 'Email alert test',
            'You requested a test from your LaraOwl notification settings. No incident was created.', identity: (string) Str::uuid()));

        return to_route('project.settings', ['current_team' => $current_team, 'project' => $project, 'tab' => 'alerts', 'section' => 'preferences']);
    }

    public function unsubscribe(Request $request, int $membership, int $project)
    {
        $member = $this->mail->members()->where('m.id', $membership)->where('p.id', $project)->firstOrFail();
        abort_unless(hash_equals(hash('sha256', strtolower(trim($member->email))), (string) $request->query('recipient')), 403);
        if ($done = $request->isMethod('post')) {
            $this->mail->save($member, array_fill_keys(array_keys($this->mail::TYPES), false));
        }

        return response()->view('emails.unsubscribe', compact('done'))->header('Cache-Control', 'no-store');
    }
}
