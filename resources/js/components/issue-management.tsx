import { displayTime, instant, useDisplayZone } from '@/lib/display-time';
import { Link, router } from '@inertiajs/react';
import { formatDistanceToNow, isValid } from 'date-fns';
import {
    Activity,
    CircleCheck,
    CircleDot,
    CircleMinus,
    Clock,
    Flag,
    GitCommitHorizontal,
    History,
    RotateCcw,
    Tag,
    User,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

type Release = {
    identity: string;
    scope: string;
    name: string;
    commit_sha?: string;
    repository?: string;
};
export type IssueReleases = {
    history: Record<string, Release | null>;
    options: Release[];
};
type Props = {
    base: string;
    issue: {
        issue_number: number;
        status: string;
        priority: string;
        assigned_to?: number | null;
        first_seen_at?: string;
        last_seen_at?: string;
        occurrences_count: number;
    };
    members: { id: number; name: string }[];
    releases?: IssueReleases;
    repository?: string;
    commit?: string;
};
const statuses = [
    { value: 'open', text: 'Open', icon: CircleDot, color: 'text-blue-500' },
    {
        value: 'resolved',
        text: 'Resolved',
        icon: CircleCheck,
        color: 'text-emerald-500',
    },
    {
        value: 'ignored',
        text: 'Ignored',
        icon: CircleMinus,
        color: 'text-muted-foreground',
    },
];
const priorities = [
    { value: 'none', text: 'No priority' },
    { value: 'low', text: 'Low' },
    { value: 'medium', text: 'Medium' },
    { value: 'high', text: 'High' },
    { value: 'critical', text: 'Critical' },
];
const labelStyle =
    'flex shrink-0 items-center gap-2 text-xs text-muted-foreground';
const rowStyle = 'flex items-center justify-between gap-2';
const tone = {
    seen: 'bg-blue-500/10 text-blue-700 hover:bg-blue-500/20 dark:text-blue-300',
    regressed:
        'bg-rose-500/10 text-rose-700 hover:bg-rose-500/20 dark:text-rose-300',
    fixed: 'bg-emerald-500/10 text-emerald-700 hover:bg-emerald-500/20 dark:text-emerald-300',
};

function ReleaseLink({
    release,
    base,
    kind = 'seen',
}: {
    release?: Release | null;
    base: string;
    kind?: keyof typeof tone;
}) {
    if (!release) {
        return null;
    }

    const params = new URLSearchParams({
        tab: 'releases',
        scope: release.scope,
        release: release.identity,
    });

    return (
        <Link
            href={base + '/insights?' + params}
            title={[release.name, release.commit_sha]
                .filter(Boolean)
                .join(' · ')}
            className={
                'max-w-full truncate rounded-md px-2 py-0.5 font-mono text-[11px] font-medium transition-colors hover:underline ' +
                tone[kind]
            }
        >
            {release.name}
        </Link>
    );
}

function Seen({
    label,
    icon: Icon,
    timestamp,
    release,
    base,
}: {
    label: string;
    icon: LucideIcon;
    timestamp?: string;
    release?: Release | null;
    base: string;
}) {
    const displayZone = useDisplayZone();
    const date = timestamp ? instant(timestamp) : null;

    return (
        <div className={rowStyle}>
            <dt className={labelStyle}>
                <Icon className="size-3.5" />
                {label}
            </dt>
            <dd className="flex min-w-0 flex-col items-end gap-1 text-right text-xs font-medium">
                {date && isValid(date) ? (
                    <time
                        dateTime={date.toISOString()}
                        title={
                            displayTime(date, displayZone) + ' ' + displayZone
                        }
                    >
                        {formatDistanceToNow(date, { addSuffix: true })}
                    </time>
                ) : (
                    <span>Unknown</span>
                )}
                <ReleaseLink release={release} base={base} />
            </dd>
        </div>
    );
}

function Setting({
    label,
    icon: Icon,
    options,
    value,
    onChange,
    disabled,
}: {
    label: string;
    icon: LucideIcon;
    options: {
        value: string;
        text: string;
        icon?: LucideIcon;
        color?: string;
    }[];
    value: string;
    onChange: (value: string) => void;
    disabled: boolean;
}) {
    return (
        <div className={rowStyle}>
            <span className={labelStyle}>
                <Icon className="size-3.5" />
                {label}
            </span>
            <Select value={value} onValueChange={onChange} disabled={disabled}>
                <SelectTrigger
                    size="sm"
                    aria-label={label}
                    className="max-w-[62%] min-w-0 rounded-lg border-border/60 bg-muted/30 px-2.5 text-xs font-medium hover:bg-muted [&>[data-slot=select-value]]:min-w-0"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent
                    position="popper"
                    align="end"
                    className="max-w-[min(20rem,85vw)] rounded-xl"
                >
                    {options.map(({ value, text, icon: OptionIcon, color }) => (
                        <SelectItem
                            className="rounded-lg text-xs"
                            key={value}
                            value={value}
                            textValue={text}
                        >
                            {OptionIcon && (
                                <OptionIcon className={'size-3.5 ' + color} />
                            )}
                            <span className="truncate" title={text}>
                                {text}
                            </span>
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

export function IssueManagement({
    base,
    issue,
    members,
    releases,
    repository,
    commit,
}: Props) {
    const [resolving, setResolving] = useState(false);
    const [version, setVersion] = useState('unspecified');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const history = releases?.history;
    const pending =
        resolving && issue.status !== 'resolved' && !!releases?.options.length;
    const cancel = () => {
        setResolving(false);
        setVersion('unspecified');
        setError('');
    };
    const save = (values: Record<string, string | null>) => {
        if (saving) {
            return;
        }

        setSaving(true);
        setError('');
        router.patch(base + '/issues/' + issue.issue_number, values, {
            preserveScroll: true,
            onSuccess: cancel,
            onError: (errors) =>
                setError(
                    Object.values(errors)[0] || 'Unable to update this issue.',
                ),
            onFinish: () => setSaving(false),
        });
    };
    const changeStatus = (status: string) => {
        cancel();

        if (status === 'resolved' && releases?.options.length) {
            setResolving(true);

            return;
        }

        if (status !== issue.status) {
            save({ status });
        }
    };
    const commitUrl =
        typeof repository === 'string' &&
        /^[\w-]+\/[\w-][\w.-]*$/.test(repository) &&
        typeof commit === 'string' &&
        /^[a-f0-9]{7,64}$/i.test(commit)
            ? 'https://github.com/' + repository + '/commit/' + commit
            : null;

    return (
        <aside className="min-w-0 lg:col-span-4" aria-label="Issue management">
            <Card className="gap-0 rounded-xl border border-border bg-card py-0 shadow-sm lg:sticky lg:top-6">
                <h2 className="border-b px-5 py-4 text-sm font-semibold">
                    Management
                </h2>
                <div className="space-y-3 px-5 py-4">
                    <Setting
                        label="Status"
                        icon={Tag}
                        value={pending ? 'resolved' : issue.status}
                        onChange={changeStatus}
                        options={statuses}
                        disabled={saving}
                    />
                    {pending && (
                        <div className="space-y-3 rounded-lg border bg-muted/20 p-3">
                            <div className="space-y-1.5">
                                <span className="text-xs font-medium">
                                    Fixed in{' '}
                                    <span className="font-normal text-muted-foreground">
                                        (optional)
                                    </span>
                                </span>
                                <Select
                                    value={version}
                                    onValueChange={setVersion}
                                    disabled={saving}
                                >
                                    <SelectTrigger
                                        size="sm"
                                        aria-label="Fix version"
                                        className="w-full min-w-0 rounded-lg border-border bg-background text-xs"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent
                                        position="popper"
                                        align="end"
                                        className="max-w-[min(20rem,85vw)] rounded-xl"
                                    >
                                        <SelectItem
                                            className="text-xs"
                                            value="unspecified"
                                        >
                                            No version specified
                                        </SelectItem>
                                        {releases?.options.map((r) => (
                                            <SelectItem
                                                key={r.identity}
                                                value={r.identity}
                                                className="font-mono text-xs"
                                            >
                                                {r.name}
                                                {r.commit_sha
                                                    ? ' · ' +
                                                      r.commit_sha.slice(0, 8)
                                                    : ''}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="flex flex-wrap justify-end gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    disabled={saving}
                                    onClick={cancel}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={saving}
                                    onClick={() =>
                                        save({
                                            status: 'resolved',
                                            ...(version === 'unspecified'
                                                ? {}
                                                : { fixed_release: version }),
                                        })
                                    }
                                >
                                    <CircleCheck />
                                    {saving ? 'Saving…' : 'Resolve'}
                                </Button>
                            </div>
                        </div>
                    )}
                    {error && (
                        <p className="text-xs text-destructive" role="alert">
                            {error}
                        </p>
                    )}
                    <Setting
                        label="Priority"
                        icon={Flag}
                        value={issue.priority}
                        options={priorities}
                        onChange={(priority) => save({ priority })}
                        disabled={saving || pending}
                    />
                    <Setting
                        label="Assignee"
                        icon={User}
                        value={issue.assigned_to?.toString() || 'unassigned'}
                        options={[
                            { value: 'unassigned', text: 'Unassigned' },
                            ...(members ?? []).map((m) => ({
                                value: String(m.id),
                                text: m.name,
                            })),
                        ]}
                        onChange={(id) =>
                            save({
                                assigned_to: id === 'unassigned' ? null : id,
                            })
                        }
                        disabled={saving || pending}
                    />
                </div>
                <dl className="mx-5 space-y-4 border-t py-5">
                    <Seen
                        label="First seen"
                        icon={Clock}
                        timestamp={issue.first_seen_at}
                        release={history?.first_release}
                        base={base}
                    />
                    <Seen
                        label="Last seen"
                        icon={History}
                        timestamp={issue.last_seen_at}
                        release={history?.last_release}
                        base={base}
                    />
                    <div className={rowStyle}>
                        <dt className={labelStyle}>
                            <Activity className="size-3.5" />
                            Total occurrences
                        </dt>
                        <dd className="rounded-md bg-muted px-2 py-0.5 text-xs font-semibold tabular-nums">
                            {Number(issue.occurrences_count).toLocaleString()}
                        </dd>
                    </div>
                </dl>
                {(history?.regressed_release || history?.fixed_release) && (
                    <dl className="mx-5 space-y-4 border-t py-4">
                        {history.regressed_release && (
                            <div className={rowStyle}>
                                <dt className={labelStyle}>
                                    <RotateCcw className="size-3.5 text-rose-500" />
                                    Regressed in
                                </dt>
                                <dd className="flex min-w-0">
                                    <ReleaseLink
                                        base={base}
                                        release={history.regressed_release}
                                        kind="regressed"
                                    />
                                </dd>
                            </div>
                        )}
                        {history.fixed_release && (
                            <div className={rowStyle}>
                                <dt className={labelStyle}>
                                    <CircleCheck className="size-3.5 text-emerald-500" />
                                    Fixed in
                                </dt>
                                <dd className="flex min-w-0">
                                    <ReleaseLink
                                        base={base}
                                        release={history.fixed_release}
                                        kind="fixed"
                                    />
                                </dd>
                            </div>
                        )}
                    </dl>
                )}
                {commitUrl && (
                    <a
                        href={commitUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="mx-5 flex items-center gap-2 border-t py-4 text-xs text-primary hover:underline"
                    >
                        <GitCommitHorizontal className="size-4" />
                        View commit{' '}
                        <span className="font-mono">{commit?.slice(0, 8)}</span>
                    </a>
                )}
            </Card>
        </aside>
    );
}
