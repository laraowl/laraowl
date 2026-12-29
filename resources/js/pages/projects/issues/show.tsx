import { Head, Link, usePage } from '@inertiajs/react';
import { formatDistanceToNow } from 'date-fns';
import { ChevronRight } from 'lucide-react';
import { DependencyIssue } from '@/components/dependency-health';
import { IssueActivity } from '@/components/issue-activity';
import { IssueInspector } from '@/components/issue-inspector';
import type { IssueContext } from '@/components/issue-inspector';
import { IssueManagement } from '@/components/issue-management';
import type { IssueReleases } from '@/components/issue-management';
import { possibleCause } from '@/components/monitoring-analysis';
import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/app-layout';
import { instant, displayTime, useDisplayZone } from '@/lib/display-time';

export default function IssueShow({
    canManageSecurity = false,
    diagnostics,
    releaseInfo,
    issue,
    related = [],
    team_members,
}: {
    diagnostics: IssueContext;
    canManageSecurity?: boolean;
    releaseInfo?: IssueReleases;
    issue: any;
    related?: {
        issue_number: number;
        title: string;
        status: string;
        reason: string;
    }[];
    team_members: any;
}) {
    const displayZone = useDisplayZone();
    const { props }: any = usePage();
    const security = issue.type === 'security';
    const latestRecord = issue.records?.[0] || null;
    const payload = latestRecord?.payload || {};
    const exception =
        issue.type === 'exception' ||
        (issue.type === 'failure' && latestRecord?.type === 'exception');
    const hints = exception
        ? possibleCause(
              payload.class || issue.title || '',
              diagnostics.events,
              related,
          )
        : [];
    const teamSlug = props.current_team?.slug || props.currentTeam?.slug;
    const projectSlug =
        props.current_project?.slug || props.currentProject?.slug;

    return (
        <div className="mx-auto max-w-[1600px] animate-in space-y-6 duration-700 fade-in slide-in-from-bottom-4">
            <Head title={`Issue #${issue.issue_number} - ${issue.title}`} />

            <header className="space-y-3">
                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                    <Link
                        href={
                            '/' +
                            teamSlug +
                            '/' +
                            projectSlug +
                            '/issues' +
                            (security ? '?type=security' : '')
                        }
                        className="hover:text-foreground"
                    >
                        Issues
                    </Link>
                    <ChevronRight className="size-3" />
                    <span>#{issue.issue_number}</span>
                    <Badge variant="outline" className="capitalize">
                        {issue.status}
                    </Badge>
                    {latestRecord?.created_at && (
                        <span
                            title={
                                latestRecord.created_at
                                    ? displayTime(
                                          latestRecord.created_at,
                                          displayZone,
                                      ) +
                                      ' ' +
                                      displayZone
                                    : undefined
                            }
                        >
                            Latest occurrence ·{' '}
                            {formatDistanceToNow(
                                instant(latestRecord.created_at),
                                { addSuffix: true },
                            )}
                        </span>
                    )}
                </div>
                <h1 className="text-2xl font-semibold tracking-tight [overflow-wrap:anywhere]">
                    {security ? issue.title : payload.class || issue.title}
                </h1>
                <p className="max-w-5xl text-base leading-relaxed [overflow-wrap:anywhere] whitespace-pre-wrap text-muted-foreground">
                    {security
                        ? issue.message
                        : (payload.message || issue.message) === '[redacted]'
                          ? 'Message hidden by privacy filters'
                          : payload.message || issue.message}
                </p>
            </header>

            <div className="grid grid-cols-1 gap-8 lg:grid-cols-12">
                {/* Main Content */}
                <div className="min-w-0 space-y-5 lg:col-span-8">
                    {hints.length > 0 && (
                        <section className="rounded-xl border bg-card px-5 py-4 text-sm">
                            <h2 className="font-semibold">
                                Possible root cause
                            </h2>
                            <ul className="mt-2 list-disc space-y-1 pl-4 text-muted-foreground">
                                {hints.map((h) => (
                                    <li key={h}>{h}</li>
                                ))}
                            </ul>
                        </section>
                    )}
                    {['runtime-eol', 'dependency-vulnerability'].includes(
                        issue.type,
                    ) ? (
                        <DependencyIssue
                            path={'/' + teamSlug + '/' + projectSlug}
                            number={issue.issue_number}
                            manage={canManageSecurity}
                        />
                    ) : (
                        <IssueInspector
                            base={'/' + teamSlug + '/' + projectSlug}
                            diagnostics={diagnostics}
                            issue={issue}
                            releases={releaseInfo?.history}
                            related={related}
                            recordedAt={latestRecord?.created_at}
                            payload={payload}
                            exception={exception}
                            feedback={
                                security &&
                                canManageSecurity &&
                                issue.status === 'open'
                                    ? `/${teamSlug}/${projectSlug}/issues/${issue.issue_number}/false-positive`
                                    : undefined
                            }
                            requestLink={
                                security &&
                                latestRecord?.type === 'request' &&
                                latestRecord.id
                                    ? `/${teamSlug}/${projectSlug}/records/${latestRecord.id}`
                                    : undefined
                            }
                        />
                    )}
                    {issue.episode_start && (
                        <section
                            aria-label="Issue impact"
                            className="overflow-hidden rounded-2xl border border-border bg-card"
                        >
                            <div className="grid grid-cols-2 gap-5 p-5 sm:grid-cols-5">
                                {[
                                    ['Occurrences', issue.episode_count],
                                    ['Affected users', issue.users_count],
                                    ['Distinct traces', issue.traces_count],
                                    ['Linked requests', issue.requests_count],
                                    ['Regressions', issue.regressions],
                                ].map(([name, value]) => (
                                    <div key={name}>
                                        <div className="text-xs text-muted-foreground">
                                            {name}
                                        </div>
                                        <div className="mt-1 text-xl font-semibold tabular-nums">
                                            {Number(value).toLocaleString()}
                                        </div>
                                    </div>
                                ))}
                            </div>
                            <p className="px-5 pb-4 text-xs text-muted-foreground">
                                Current incident ·{' '}
                                {issue.manual_priority
                                    ? 'Manual priority'
                                    : 'Priority based on impact'}{' '}
                                · Only identified users and traces count.
                            </p>
                            {related.length > 0 && (
                                <div className="border-t border-border px-5 py-3">
                                    <h2 className="mb-2 text-sm font-semibold">
                                        Related issues
                                    </h2>
                                    {related.map((other) => (
                                        <Link
                                            key={other.issue_number}
                                            href={
                                                '/' +
                                                teamSlug +
                                                '/' +
                                                projectSlug +
                                                '/issues/' +
                                                other.issue_number
                                            }
                                            className="flex items-center justify-between gap-3 py-2 text-sm hover:underline"
                                        >
                                            <span className="truncate">
                                                #{other.issue_number}{' '}
                                                {other.title}
                                            </span>
                                            <span className="shrink-0 text-xs text-muted-foreground">
                                                {other.reason}
                                            </span>
                                        </Link>
                                    ))}
                                </div>
                            )}
                        </section>
                    )}
                    <IssueActivity
                        key={
                            teamSlug +
                            '/' +
                            projectSlug +
                            '/' +
                            issue.issue_number
                        }
                        entries={issue.activities ?? []}
                        action={`/${teamSlug}/${projectSlug}/issues/${issue.issue_number}/comments`}
                    />
                </div>

                <IssueManagement
                    key={projectSlug + '-' + issue.issue_number}
                    base={'/' + teamSlug + '/' + projectSlug}
                    issue={issue}
                    members={team_members}
                    releases={releaseInfo}
                    repository={payload.repository}
                    commit={payload.commit_sha}
                />
            </div>
        </div>
    );
}

IssueShow.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[
            { title: 'Issues', href: '#' },
            { title: 'Details', href: '#' },
        ]}
    />
);
