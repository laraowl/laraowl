import { displayTime, instant, useDisplayZone } from '@/lib/display-time';
import { useForm } from '@inertiajs/react';
import { formatDistanceToNow } from 'date-fns';
import {
    CircleCheck,
    Flag,
    History,
    LoaderCircle,
    MessageSquare,
    RotateCcw,
    Send,
    UserRound,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { useHydrated } from '@/hooks/use-hydrated';
import { useInitials } from '@/hooks/use-initials';

type Entry = {
    id: number;
    type: string;
    content: string;
    created_at: string;
    user?: { name: string; avatar?: string } | null;
};

const icons: Record<string, typeof History> = {
    status_change: CircleCheck,
    priority_change: Flag,
    assignment: UserRound,
    regression: RotateCcw,
};

function TimelineEntry({ entry }: { entry: Entry }) {
    const displayZone = useDisplayZone();
    const initials = useInitials();
    const name = entry.user?.name || 'System';
    const date = instant(entry.created_at);
    const comment = entry.type === 'comment';
    const Icon = icons[entry.type] ?? History;

    return (
        <li className="relative flex min-w-0 gap-3 pb-5 before:absolute before:inset-y-0 before:start-3 before:w-px before:bg-border last:pb-0 last:before:hidden">
            <div
                className="relative flex size-6 shrink-0 items-center justify-center rounded-full bg-card ring-4 ring-card"
                aria-hidden="true"
            >
                {comment ? (
                    <Avatar size="sm">
                        {entry.user?.avatar && (
                            <AvatarImage src={entry.user.avatar} alt="" />
                        )}
                        <AvatarFallback className="bg-muted font-medium text-foreground">
                            {initials(name)}
                        </AvatarFallback>
                    </Avatar>
                ) : (
                    <Icon className="size-3.5 text-muted-foreground" />
                )}
            </div>
            <div className="min-w-0 flex-1">
                <div className="flex min-h-6 flex-wrap items-center gap-x-2 gap-y-0.5 text-xs">
                    <span
                        className="font-semibold [overflow-wrap:anywhere]"
                        dir="auto"
                    >
                        {name}
                    </span>
                    {!comment && (
                        <span className="[overflow-wrap:anywhere] text-muted-foreground">
                            {entry.content}
                        </span>
                    )}
                    <time
                        className="ms-auto text-muted-foreground"
                        dateTime={entry.created_at}
                        title={
                            displayTime(date, displayZone) + ' ' + displayZone
                        }
                    >
                        {formatDistanceToNow(date, { addSuffix: true })}
                    </time>
                </div>
                {comment && (
                    <p
                        dir="auto"
                        className="mt-1 text-sm leading-relaxed [overflow-wrap:anywhere] whitespace-pre-wrap"
                    >
                        {entry.content}
                    </p>
                )}
            </div>
        </li>
    );
}

export function IssueActivity({
    entries,
    action,
}: {
    entries: Entry[];
    action: string;
}) {
    const { data, setData, post, processing, reset, errors, clearErrors } =
        useForm({ comment: '' });
    const count = entries.filter((entry) => entry.type === 'comment').length;
    const canPost = !processing && !!data.comment.trim();
    const mac = useHydrated() && /Mac|iPhone|iPad/.test(navigator.platform);

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        if (!canPost) {
            return;
        }

        post(action, {
            preserveScroll: true,
            onSuccess: () => reset('comment'),
        });
    }

    return (
        <section
            aria-labelledby="issue-activity-heading"
            className="overflow-hidden rounded-xl border border-border bg-card"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 px-5 py-4">
                <h2
                    id="issue-activity-heading"
                    className="flex items-center gap-2 text-sm font-semibold"
                >
                    <MessageSquare
                        aria-hidden="true"
                        className="size-4 text-muted-foreground"
                    />
                    Activity
                </h2>
                <span className="text-xs text-muted-foreground">
                    {count.toLocaleString()}{' '}
                    {count === 1 ? 'comment' : 'comments'}
                </span>
            </div>
            {entries.length > 0 && (
                <ol className="border-t border-border px-5 py-4">
                    {entries.map((entry) => (
                        <TimelineEntry key={entry.id} entry={entry} />
                    ))}
                </ol>
            )}
            <form onSubmit={submit} className="px-4 pb-4 sm:px-5 sm:pb-5">
                <div className="overflow-hidden rounded-lg border border-border bg-background/60 transition-shadow focus-within:border-ring focus-within:ring-2 focus-within:ring-ring/20">
                    <textarea
                        aria-label="Add a comment"
                        aria-invalid={!!errors.comment}
                        aria-describedby={
                            errors.comment ? 'issue-comment-error' : undefined
                        }
                        dir="auto"
                        rows={2}
                        placeholder="Add a comment…"
                        readOnly={processing}
                        value={data.comment}
                        onChange={(event) => {
                            setData('comment', event.target.value);

                            if (errors.comment) {
                                clearErrors('comment');
                            }
                        }}
                        onKeyDown={(event) => {
                            if (
                                event.key === 'Enter' &&
                                (event.metaKey || event.ctrlKey) &&
                                !event.nativeEvent.isComposing
                            ) {
                                event.preventDefault();

                                if (canPost && !event.repeat) {
                                    event.currentTarget.form?.requestSubmit();
                                }
                            }
                        }}
                        className="block field-sizing-content max-h-64 min-h-20 w-full resize-none bg-transparent px-3.5 py-3 text-sm leading-relaxed outline-none placeholder:text-muted-foreground"
                    />
                    <div className="flex items-center justify-end gap-3 border-t border-border/70 bg-muted/20 px-3 py-2">
                        <span
                            aria-hidden="true"
                            className="hidden items-center gap-1 text-xs text-muted-foreground sm:flex"
                        >
                            <kbd className="rounded border border-border bg-card px-1.5 py-0.5 font-sans text-[11px]">
                                {mac ? '⌘' : 'Ctrl'}
                            </kbd>
                            <kbd className="rounded border border-border bg-card px-1.5 py-0.5 font-sans text-[11px]">
                                Enter
                            </kbd>
                        </span>
                        <Button
                            type="submit"
                            size="sm"
                            aria-keyshortcuts="Meta+Enter Control+Enter"
                            disabled={!canPost}
                            className="gap-1.5 rounded-lg px-3 text-xs font-medium"
                        >
                            {processing ? (
                                <LoaderCircle className="size-3.5 animate-spin" />
                            ) : (
                                <Send className="size-3.5" />
                            )}
                            {processing ? 'Posting…' : 'Post comment'}
                        </Button>
                    </div>
                </div>
                {errors.comment && (
                    <p
                        id="issue-comment-error"
                        role="alert"
                        className="mt-2 text-xs text-destructive"
                    >
                        {errors.comment}
                    </p>
                )}
            </form>
        </section>
    );
}
