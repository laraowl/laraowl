import { displayTime, instant, useDisplayZone } from '@/lib/display-time';
import { Link, router, usePage } from '@inertiajs/react';
import { formatDistanceToNow } from 'date-fns';
import {
    ArrowUpRight,
    Bell,
    BellRing,
    CheckCheck,
    Inbox,
    Check,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { LoadingState } from '@/components/empty-state';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverDescription,
    PopoverTitle,
    PopoverTrigger,
} from '@/components/ui/popover';
import { projectChannel } from '@/hooks/project-channel';
import { useHydrated } from '@/hooks/use-hydrated';
import { cn } from '@/lib/utils';

export type Notice = {
    id: number;
    title: string;
    href: string;
    message: string;
    time: string;
    read_at: string | null;
};
type Feed = {
    unread: number;
    items: Notice[];
    pending: Notice[];
};

export function NoticeList({
    items,
    busy = false,
    onRead,
    path,
    onOpen,
    onReadFinished,
}: {
    items: Notice[];
    busy?: boolean;
    onRead: (notice: Notice) => void;
    path: string;
    onOpen?: (notice: Notice) => void;
    onReadFinished?: () => void;
}) {
    const displayZone = useDisplayZone();
    const hydrated = useHydrated();

    return (
        <ul className="divide-y divide-border">
            {items.map((item) => {
                const read = !!item.read_at;
                const label = 'Mark as read';
                const date = instant(item.time);

                return (
                    <li
                        key={item.id}
                        className={cn(
                            'group relative flex items-start gap-3 px-4 py-3 transition-colors focus-within:bg-muted/70 hover:bg-muted/70',
                            !read && 'bg-blue-500/[0.035]',
                        )}
                    >
                        <span
                            className={cn(
                                'mt-1.5 size-2 shrink-0 rounded-full',
                                !read ? 'bg-blue-500' : 'border border-border',
                            )}
                        >
                            <span className="sr-only">
                                {read ? 'Read' : 'Unread'}
                            </span>
                        </span>
                        <div className="min-w-0 flex-1 space-y-1 wrap-anywhere">
                            <p
                                className={cn(
                                    'text-sm',
                                    read
                                        ? 'font-medium text-foreground/75'
                                        : 'font-semibold',
                                )}
                            >
                                <a
                                    href={item.href}
                                    className="after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                    onClick={(event) => {
                                        if (
                                            event.metaKey ||
                                            event.ctrlKey ||
                                            event.shiftKey ||
                                            event.altKey ||
                                            event.button !== 0
                                        ) {
                                            return;
                                        }

                                        event.preventDefault();
                                        onOpen?.(item);

                                        if (read) {
                                            router.visit(item.href);
                                        } else {
                                            router.patch(
                                                path + '/' + item.id,
                                                { read: true, open: true },
                                                {
                                                    preserveState: false,
                                                    onFinish: onReadFinished,
                                                    onError: () =>
                                                        toast.error(
                                                            'Could not open this alert.',
                                                        ),
                                                },
                                            );
                                        }
                                    }}
                                >
                                    {item.title}
                                    <ArrowUpRight
                                        aria-hidden
                                        className="ml-1 inline size-3.5 text-muted-foreground opacity-60 transition-opacity group-hover:opacity-100"
                                    />
                                </a>
                            </p>
                            <p className="text-xs leading-relaxed whitespace-pre-wrap text-muted-foreground">
                                {item.message}
                            </p>
                            <time
                                className="block text-[11px] text-muted-foreground"
                                dateTime={item.time}
                                title={
                                    hydrated
                                        ? displayTime(date, displayZone) +
                                          ' ' +
                                          displayZone
                                        : undefined
                                }
                            >
                                {hydrated
                                    ? formatDistanceToNow(date, {
                                          addSuffix: true,
                                      })
                                    : item.time.slice(0, 10)}
                            </time>
                        </div>
                        {!read && (
                            <Button
                                disabled={busy}
                                size="icon-sm"
                                variant="ghost"
                                title={label}
                                aria-label={label + ' · ' + item.title}
                                className="relative z-10 text-muted-foreground"
                                onClick={() => onRead(item)}
                            >
                                <Check />
                            </Button>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

export function AlertInbox({
    base,
    project,
}: {
    base: string;
    project: string;
}) {
    const { props, component } = usePage();
    const onInbox = component === 'dashboard/explore' && props.mode === 'inbox';
    const [open, setOpen] = useState(false);
    const [onlyUnread, setOnlyUnread] = useState(false);
    const [count, setCount] = useState(0);
    const [feed, setFeed] = useState<Feed>();
    const [error, setError] = useState(false);
    const [busy, setBusy] = useState(false);
    const [refresh, setRefresh] = useState(0);
    const projectId = (props.currentProject as { id?: number } | undefined)?.id;
    useEffect(() => {
        if (!window.Echo || !projectId) {
            return;
        }

        const { channel, connection, release } = projectChannel(projectId);
        let timer: ReturnType<typeof setTimeout> | undefined;
        const refreshInbox = () => {
            if (timer) {
                return;
            }

            timer = setTimeout(() => {
                timer = undefined;

                if (onInbox && !open) {
                    router.reload({ only: ['results', 'unread'] });
                } else {
                    setRefresh((prev) => prev + 1);
                }

                if (!open && !onInbox && !document.hidden) {
                    toast.info('New alert · ' + project, {
                        id: 'alert-' + projectId,
                    });
                }
            }, 250);
        };
        const reconnect = () => {
            if (onInbox && !open) {
                router.reload({ only: ['results', 'unread'] });
            } else {
                setRefresh((value) => value + 1);
            }
        };
        connection?.bind('connected', reconnect);
        channel.listen('.AlertRaised', refreshInbox);

        return () => {
            clearTimeout(timer);
            channel.stopListening('.AlertRaised', refreshInbox);
            connection?.unbind('connected', reconnect);
            release();
        };
    }, [projectId, project, open, onInbox]);

    const path = base + '/inbox';
    const href = path + (onlyUnread ? '?unread=1' : '');
    const unread = onInbox && !open ? Number(props.unread) : count;

    useEffect(() => {
        let controller: AbortController | undefined;
        async function load() {
            if (document.hidden || busy || (onInbox && !open)) {
                return;
            }

            controller?.abort();
            const request = new AbortController();
            controller = request;

            try {
                const res = await fetch(
                    path + (open ? '?preview=1' : '?count=1'),
                    {
                        headers: { Accept: 'application/json' },
                        signal: request.signal,
                        cache: 'no-store',
                        redirect: 'error',
                    },
                );

                if (!res.ok) {
                    throw new Error();
                }

                const data = await res.json();

                if (request.signal.aborted) {
                    return;
                }

                setCount(data.unread);

                if (open) {
                    setFeed(data);
                } else {
                    setFeed((current) =>
                        current?.unread === data.unread ? current : undefined,
                    );
                }

                setError(false);
            } catch {
                if (!request.signal.aborted && open) {
                    setError(true);
                }
            }
        }
        void load();
        const timer = window.setInterval(load, 60000);
        document.addEventListener('visibilitychange', load);

        return () => {
            controller?.abort();
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', load);
        };
    }, [open, path, busy, refresh, onInbox]);

    async function mark(item?: Notice) {
        if (busy || item?.read_at || !feed?.items.length) {
            return;
        }

        setBusy(true);

        try {
            const res = await fetch(path + '/' + (item?.id ?? 'read-all'), {
                method: 'PATCH',
                redirect: 'error',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content ?? '',
                },
                body: JSON.stringify(
                    item ? { read: true } : { through: feed.items[0].id },
                ),
            });

            if (!res.ok) {
                throw new Error();
            }

            const readAt = new Date().toISOString();
            const next = item ? Math.max(0, feed.unread - 1) : 0;
            setCount(next);
            setFeed({
                ...feed,
                unread: next,
                items: feed.items.map((notice) =>
                    !notice.read_at && (!item || notice.id === item.id)
                        ? { ...notice, read_at: readAt }
                        : notice,
                ),
                pending: item
                    ? feed.pending.filter((notice) => notice.id !== item.id)
                    : [],
            });

            if (onInbox) {
                router.reload({ only: ['results', 'unread'] });
            }

            if (!item) {
                toast.success('Alerts marked as read');
            }
        } catch {
            toast.error('Could not update alerts. Try again.');
        } finally {
            setBusy(false);
        }
    }
    const visible = onlyUnread ? feed?.pending : feed?.items;

    return (
        <Popover
            open={open}
            onOpenChange={(value) => {
                setOpen(value);
                setError(false);
                setOnlyUnread(false);
            }}
        >
            <PopoverTrigger
                className="relative flex size-8 shrink-0 items-center justify-center rounded-md border border-border bg-muted/50 text-muted-foreground hover:bg-muted hover:text-foreground data-[state=open]:bg-muted data-[state=open]:text-foreground md:size-9"
                aria-label={'Alert inbox, ' + unread + ' unread'}
                title="Alert inbox"
            >
                <Bell className="size-4" />
                {unread > 0 && (
                    <span className="absolute -top-1.5 -right-1.5 min-w-4 rounded-full bg-red-500 px-1 text-[10px] leading-4 font-bold text-white ring-2 ring-background">
                        {unread > 99 ? '99+' : unread}
                    </span>
                )}
            </PopoverTrigger>
            <PopoverContent
                aria-label="Alert inbox"
                align="end"
                sideOffset={10}
                collisionPadding={12}
                className="grid max-h-[min(28rem,var(--radix-popover-content-available-height))] w-[23rem] max-w-[calc(100vw-1.5rem)] grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden rounded-xl border border-border bg-card p-0 shadow-2xl ring-0"
            >
                <div className="border-b border-border px-4 pt-4">
                    <PopoverTitle className="flex items-center gap-2 text-base font-bold">
                        <BellRing className="size-4" />
                        Alert inbox
                    </PopoverTitle>
                    <PopoverDescription className="mt-1 truncate text-xs">
                        {project} · {unread.toLocaleString()} unread
                    </PopoverDescription>
                    <div className="mt-1 flex items-center justify-between gap-1">
                        <div className="relative grid grid-cols-2">
                            <span
                                aria-hidden
                                className={cn(
                                    'pointer-events-none absolute inset-x-0 bottom-0 h-0.5 w-1/2 rounded-full bg-foreground motion-safe:transition-transform motion-safe:duration-200 motion-safe:ease-out',
                                    onlyUnread && 'translate-x-full',
                                )}
                            />
                            {[false, true].map((value) => (
                                <button
                                    key={String(value)}
                                    aria-pressed={onlyUnread === value}
                                    className={cn(
                                        'px-1.5 py-3 text-xs font-semibold transition-colors',
                                        value === onlyUnread
                                            ? 'text-foreground'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                    onClick={() => setOnlyUnread(value)}
                                >
                                    {value ? 'Unread' : 'All'}
                                </button>
                            ))}
                        </div>
                        <button
                            className="flex items-center gap-1 text-[11px] font-semibold text-muted-foreground hover:text-foreground disabled:opacity-50"
                            disabled={busy || !unread || !feed?.items.length}
                            onClick={() => mark()}
                        >
                            <CheckCheck className="size-4" />
                            Mark all as read
                        </button>
                    </div>
                </div>
                <div
                    key={String(onlyUnread)}
                    className="min-h-0 overflow-y-auto overscroll-contain motion-safe:animate-in motion-safe:duration-150 motion-safe:ease-out motion-safe:fade-in-70 motion-safe:slide-in-from-bottom-1"
                    aria-live="polite"
                >
                    {error ? (
                        <div className="p-8 text-center">
                            Unable to load alerts.{' '}
                            <button
                                className="underline"
                                onClick={() => {
                                    setError(false);
                                    setRefresh((x) => x + 1);
                                }}
                            >
                                Retry
                            </button>
                        </div>
                    ) : !visible ? (
                        <LoadingState label="Loading alerts…" />
                    ) : visible.length ? (
                        <NoticeList
                            items={visible}
                            busy={busy}
                            onRead={mark}
                            path={path}
                            onReadFinished={() => setBusy(false)}
                            onOpen={(item) => {
                                setOpen(false);

                                if (!item.read_at) {
                                    // Closing the popover triggers a count fetch. Wait for the read to commit first.
                                    setBusy(true);
                                    setFeed(undefined);
                                    setCount((current) =>
                                        Math.max(0, current - 1),
                                    );
                                }
                            }}
                        />
                    ) : (
                        <div className="flex flex-col items-center gap-2 px-5 py-12 text-center">
                            <Inbox className="mb-2 size-8 text-muted-foreground" />
                            <p className="font-semibold">
                                {onlyUnread ? 'All caught up' : 'No alerts yet'}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {onlyUnread
                                    ? 'You have no unread alerts.'
                                    : 'New alerts for this project will appear here.'}
                            </p>
                        </div>
                    )}
                </div>
                <Link
                    href={href}
                    onClick={() => setOpen(false)}
                    className="flex items-center justify-center gap-1 border-t border-border bg-muted/30 p-3 text-xs font-semibold hover:bg-muted"
                >
                    {onlyUnread ? 'View unread alerts' : 'View all alerts'}
                    <ArrowUpRight className="size-3.5" />
                </Link>
            </PopoverContent>
        </Popover>
    );
}
