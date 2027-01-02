import { Link } from '@inertiajs/react';
import { Activity, Radio } from 'lucide-react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { MonitoringQuery } from '@/lib/monitoring-query';
import { monitoringQuery } from '@/lib/monitoring-query';
import { requests } from '@/routes';
import { live } from '@/routes/requests';

/**
 * Switches between the Requests views: traffic grouped by route, or every
 * request as it arrives.
 */
export function RequestsNav({
    teamSlug,
    projectSlug,
    period,
    from,
    to,
}: MonitoringQuery & {
    teamSlug: string;
    projectSlug: string;
}) {
    const { isCurrentUrl } = useCurrentUrl();
    const routeArgs = { current_team: teamSlug, project: projectSlug };
    const query = monitoringQuery({ period, from, to });

    const tabs = [
        {
            title: 'By Route',
            href: requests.url(routeArgs, query),
            icon: Activity,
        },
        {
            title: 'Live',
            href: live.url(routeArgs, query),
            icon: Radio,
        },
    ];

    return (
        <nav className="flex items-center gap-1 border-b border-border/50 pb-4">
            {tabs.map((tab) => (
                <Link
                    key={tab.title}
                    href={tab.href}
                    className={`flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition-all ${
                        isCurrentUrl(tab.href)
                            ? 'border border-primary/20 bg-primary/10 text-primary'
                            : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                    }`}
                >
                    <tab.icon className="size-3.5" />
                    {tab.title}
                </Link>
            ))}
        </nav>
    );
}
