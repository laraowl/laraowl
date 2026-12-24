import { Link, router } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowDown,
    ArrowUp,
    ArrowUpRight,
    CornerDownLeft,
    FileText,
    HardDrive,
    Layers,
    LoaderCircle,
    Search,
    Tags,
    Workflow,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useHydrated } from '@/hooks/use-hydrated';
import { appendMonitoringQuery } from '@/lib/monitoring-query';
import type { MonitoringQuery } from '@/lib/monitoring-query';
import { cn } from '@/lib/utils';

type Matches = {
    issues: { issue_number: number; title: string; status: string }[];
    records: { id: number; title: string; type: string }[];
};
type SearchProps = { base: string; project: string; range: MonitoringQuery };

function SearchPanel({
    base,
    project,
    range,
    close,
}: SearchProps & { close: () => void }) {
    const [input, setInput] = useState('');
    const [active, setActive] = useState(0);
    const [response, setResponse] = useState<{
        url: string;
        data: Matches | null;
    }>();
    const list = useRef<HTMLDivElement>(null);
    const term = input.trim();
    const href = (path: string) => appendMonitoringQuery(base + path, range);
    const url =
        href('/search') +
        (range.period ? '&q=' : '?q=') +
        encodeURIComponent(term);
    const loading = !!term && response?.url !== url;
    const matches = response?.url === url ? response.data : undefined;

    useEffect(() => {
        if (!term) {
            return;
        }

        const request = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const res = await fetch(url, {
                    signal: request.signal,
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    redirect: 'error',
                });

                if (!res.ok) {
                    throw new Error();
                }

                const data = await res.json();

                if (!request.signal.aborted) {
                    setResponse({ url, data });
                }
            } catch {
                if (!request.signal.aborted) {
                    setResponse({ url, data: null });
                }
            }
        }, 250);

        return () => {
            window.clearTimeout(timer);
            request.abort();
        };
    }, [url, term]);

    const options = term
        ? [
              ...(matches?.issues ?? []).map((issue) => ({
                  group: 'Issues',
                  label: `#${issue.issue_number} ${issue.title}`,
                  meta: issue.status,
                  icon: AlertCircle,
                  url: href('/issues/' + issue.issue_number),
              })),
              ...(matches?.records ?? []).map((record) => ({
                  group: 'Records',
                  label: record.title,
                  meta: record.type,
                  icon: FileText,
                  url: href('/records/' + record.id),
              })),
          ]
        : [
              { label: 'Requests', path: '/requests', icon: Layers },
              { label: 'Issues', path: '/issues', icon: AlertCircle },
              { label: 'Custom events', path: '/events', icon: Tags },
              { label: 'Storage analytics', path: '/storage', icon: HardDrive },
              { label: 'Flows', path: '/flows', icon: Workflow },
          ].map((item) => ({
              ...item,
              group: 'Quick links',
              url: href(item.path),
              meta: '',
          }));

    function move(step: number) {
        if (!options.length) {
            return;
        }

        const index = (active + step + options.length) % options.length;
        setActive(index);
        list.current
            ?.querySelectorAll('[role="option"]')
            [index]?.scrollIntoView({ block: 'nearest' });
    }

    return (
        <>
            <div className="flex h-16 items-center gap-3 border-b border-border pr-14 pl-4 sm:pr-16 sm:pl-5">
                {loading ? (
                    <LoaderCircle className="size-5 shrink-0 animate-spin text-muted-foreground" />
                ) : (
                    <Search className="size-5 shrink-0 text-muted-foreground" />
                )}
                <input
                    autoFocus
                    role="combobox"
                    aria-label="Search records and issues"
                    aria-autocomplete="list"
                    aria-expanded="true"
                    aria-controls="project-results"
                    aria-activedescendant={
                        options[active] ? 'match-' + active : undefined
                    }
                    className="min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted-foreground"
                    maxLength={120}
                    placeholder="Search records and issues…"
                    value={input}
                    onChange={(e) => {
                        setInput(e.target.value);
                        setActive(0);

                        if (list.current) {
                            list.current.scrollTop = 0;
                        }
                    }}
                    onKeyDown={(e) => {
                        if (e.nativeEvent.isComposing) {
                            return;
                        }

                        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                            e.preventDefault();
                            move(e.key === 'ArrowDown' ? 1 : -1);
                        } else if (
                            e.key === 'Enter' &&
                            (options[active] || term)
                        ) {
                            e.preventDefault();
                            close();
                            router.visit(options[active]?.url ?? url);
                        }
                    }}
                />
            </div>
            <div
                ref={list}
                className="min-h-0 overflow-y-auto overscroll-contain p-2"
            >
                {!term && (
                    <p className="px-3 pt-2 pb-1 text-xs leading-relaxed text-muted-foreground">
                        Search routes, SQL or messages. Use the full ID for a
                        trace or user.
                    </p>
                )}
                {term && !options.length && (
                    <p
                        role="status"
                        className="p-8 text-center text-sm text-muted-foreground"
                    >
                        {loading
                            ? 'Searching…'
                            : matches === null
                              ? 'Search failed. Open the full search to retry.'
                              : 'No matches in this time range.'}
                    </p>
                )}
                <div
                    id="project-results"
                    role="listbox"
                    aria-label="Search results"
                >
                    {options.map(
                        (
                            { label, meta, icon: Icon, group, url: target },
                            index,
                        ) => (
                            <div key={target}>
                                {group !== options[index - 1]?.group && (
                                    <div className="px-3 pt-3 pb-2 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                        {group}
                                    </div>
                                )}
                                <Link
                                    href={target}
                                    role="option"
                                    tabIndex={-1}
                                    id={'match-' + index}
                                    aria-selected={index === active}
                                    onMouseMove={() => setActive(index)}
                                    onClick={close}
                                    className={cn(
                                        'flex items-center gap-3 rounded-lg px-3 py-3 text-sm',
                                        active === index
                                            ? 'bg-muted text-foreground'
                                            : 'text-foreground/80',
                                    )}
                                >
                                    <Icon className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="min-w-0 flex-1 truncate">
                                        {label}
                                    </span>
                                    {meta && (
                                        <span className="max-w-28 truncate font-mono text-[10px] text-muted-foreground uppercase">
                                            {meta}
                                        </span>
                                    )}
                                    {active === index ? (
                                        <CornerDownLeft className="size-3.5 shrink-0" />
                                    ) : (
                                        <span className="size-3.5 shrink-0" />
                                    )}
                                </Link>
                            </div>
                        ),
                    )}
                </div>
            </div>
            <div className="flex items-center justify-between gap-3 border-t border-border bg-muted/30 px-5 py-3 text-xs text-muted-foreground">
                <span className="min-w-0 truncate">
                    {project} ·{' '}
                    {range.period === 'custom'
                        ? range.from + ' – ' + range.to
                        : range.period}
                </span>
                {term ? (
                    <Link
                        onClick={close}
                        href={url}
                        className="flex shrink-0 items-center gap-1 text-foreground hover:underline"
                    >
                        View all results <ArrowUpRight className="size-3.5" />
                    </Link>
                ) : (
                    <span className="hidden items-center gap-1 sm:flex">
                        <ArrowUp className="size-3" />
                        <ArrowDown className="size-3" /> Navigate{' '}
                        <CornerDownLeft className="ml-3 size-3" /> Open
                    </span>
                )}
            </div>
        </>
    );
}

export function GlobalSearch(props: SearchProps) {
    const hydrated = useHydrated();
    const [open, setOpen] = useState(false);
    useEffect(() => {
        function shortcut(e: KeyboardEvent) {
            if (
                (e.metaKey || e.ctrlKey) &&
                e.key.toLowerCase() === 'k' &&
                !e.altKey &&
                !e.isComposing
            ) {
                if (
                    !open &&
                    document.querySelector('[role="dialog"][data-state="open"]')
                ) {
                    return;
                }

                e.preventDefault();

                if (!e.repeat) {
                    setOpen((value) => !value);
                }
            }
        }
        window.addEventListener('keydown', shortcut);

        return () => window.removeEventListener('keydown', shortcut);
    }, [open]);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger
                aria-label="Global search"
                title="Global search (⌘K / Ctrl+K)"
                aria-keyshortcuts="Meta+k Control+k"
                className="inline-flex h-8 w-8 shrink-0 items-center justify-center gap-2 rounded-md border border-border bg-muted/50 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground data-[state=open]:bg-muted data-[state=open]:text-foreground md:h-9 xl:w-40 xl:justify-start xl:px-3"
            >
                <Search className="size-4" />
                <span className="hidden text-xs xl:inline">Search…</span>
                <kbd className="ml-auto hidden rounded border border-border bg-background px-1.5 py-0.5 font-sans text-[10px] font-medium xl:inline">
                    {hydrated && /Mac|iPhone|iPad/.test(navigator.platform)
                        ? '⌘ K'
                        : 'Ctrl K'}
                </kbd>
            </DialogTrigger>
            <DialogContent className="h-[min(27rem,85dvh)] grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden rounded-2xl border border-border bg-card p-0 shadow-2xl sm:max-w-[38rem]">
                <DialogTitle className="sr-only">Global search</DialogTitle>
                <DialogDescription className="sr-only">
                    Search records and issues in {props.project} or jump to a
                    project page.
                </DialogDescription>
                <SearchPanel {...props} close={() => setOpen(false)} />
            </DialogContent>
        </Dialog>
    );
}
