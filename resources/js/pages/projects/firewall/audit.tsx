import { displayTime, useDisplayZone } from '@/lib/display-time';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    Activity,
    Filter,
    List,
    LayoutGrid,
    Shield,
    Search,
    Clock,
    Globe,
    ShieldCheck,
    ShieldAlert,
} from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/empty-state';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { ConnectCloudflare } from './components/connect-cloudflare';

const ActionBadge = ({ action }: { action: string }) => {
    switch (action.toLowerCase()) {
        case 'block':
            return (
                <Badge className="gap-1.5 border-red-500/20 bg-red-500/10 text-[9px] font-black text-red-500 uppercase">
                    <ShieldAlert className="size-3" /> Blocked
                </Badge>
            );
        case 'challenge':
            return (
                <Badge className="gap-1.5 border-orange-500/20 bg-orange-500/10 text-[9px] font-black text-orange-500 uppercase">
                    <Shield className="size-3" /> Challenged
                </Badge>
            );
        case 'allow':
            return (
                <Badge className="gap-1.5 border-emerald-500/20 bg-emerald-500/10 text-[9px] font-black text-emerald-500 uppercase">
                    <ShieldCheck className="size-3" /> Allowed
                </Badge>
            );
        default:
            return (
                <Badge
                    variant="outline"
                    className="text-[9px] font-black uppercase"
                >
                    {action}
                </Badge>
            );
    }
};

export default function FirewallAudit({
    isConfigured,
    logs,
}: {
    isConfigured: boolean;
    logs: any[];
}) {
    const displayZone = useDisplayZone();
    const { props }: any = usePage();
    const teamSlug = props.currentTeam?.slug || props.current_team?.slug;
    const projectSlug =
        props.currentProject?.slug || props.current_project?.slug;

    const [search, setSearch] = useState('');
    const term = search.trim().toLowerCase();
    const filtered = logs.filter((log) =>
        [log.action, log.description, log.user, log.target].some((value) =>
            String(value ?? '')
                .toLowerCase()
                .includes(term),
        ),
    );
    const navItems = [
        {
            title: 'Overview',
            href: `/${teamSlug}/${projectSlug}/firewall`,
            icon: LayoutGrid,
        },
        {
            title: 'Traffic',
            href: `/${teamSlug}/${projectSlug}/firewall/traffic`,
            icon: Activity,
        },
        {
            title: 'Rules',
            href: `/${teamSlug}/${projectSlug}/firewall/rules`,
            icon: Filter,
        },
        {
            title: 'Audit Log',
            href: `/${teamSlug}/${projectSlug}/firewall/audit`,
            icon: List,
            active: true,
        },
    ];

    return (
        <div>
            <Head title="Firewall Audit Log" />

            <div className="animate-in space-y-8 duration-700 fade-in">
                {/* Secondary Nav */}
                <div className="grid grid-cols-2 items-center gap-1 border-b border-border/50 pb-4 sm:flex sm:flex-wrap">
                    {navItems.map((item) => (
                        <Link
                            key={item.title}
                            href={item.href}
                            className={`flex items-center gap-2 rounded-lg px-2 py-2 text-xs font-bold transition-all sm:px-4 ${
                                item.active
                                    ? 'border border-primary/20 bg-primary/10 text-primary'
                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                            }`}
                        >
                            <item.icon className="size-3.5" />
                            {item.title}
                        </Link>
                    ))}
                </div>

                {!isConfigured ? (
                    <ConnectCloudflare />
                ) : (
                    <div className="space-y-6">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex flex-col gap-1">
                                <h2 className="text-xl font-black tracking-tight text-foreground">
                                    Audit Log
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Track manual and automated firewall actions.
                                </p>
                            </div>
                            <div className="relative w-full sm:w-64">
                                <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    type="search"
                                    aria-label="Filter audit logs"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Filter audit logs"
                                    className="h-9 border-border bg-muted/50 pl-9 text-xs"
                                />
                            </div>
                        </div>

                        <Card className="overflow-hidden border-border bg-card shadow-xl">
                            <div className="overflow-x-auto">
                                <table className="w-full border-collapse text-left">
                                    <thead>
                                        <tr className="border-b border-border bg-muted/30">
                                            <th className="p-4 text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Action
                                            </th>
                                            <th className="p-4 text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Description
                                            </th>
                                            <th className="p-4 text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Target
                                            </th>
                                            <th className="p-4 text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Changed By
                                            </th>
                                            <th className="p-4 text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                                                Date
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {filtered.map((log) => (
                                            <tr
                                                key={log.id}
                                                className="group transition-colors hover:bg-muted/20"
                                            >
                                                <td className="p-4">
                                                    <ActionBadge
                                                        action={log.action}
                                                    />
                                                </td>
                                                <td className="p-4">
                                                    <span className="text-xs font-bold text-foreground">
                                                        {log.description}
                                                    </span>
                                                </td>
                                                <td className="p-4">
                                                    <div className="flex items-center gap-2">
                                                        <Globe className="size-3.5 text-muted-foreground" />
                                                        <code className="rounded border border-border bg-muted px-1.5 py-0.5 font-mono text-[10px]">
                                                            {log.target}
                                                        </code>
                                                    </div>
                                                </td>
                                                <td className="p-4">
                                                    <div className="flex items-center gap-2">
                                                        <div className="flex size-6 items-center justify-center rounded-full border border-primary/20 bg-primary/10 text-[10px] font-black text-primary">
                                                            {log.user.charAt(0)}
                                                        </div>
                                                        <span className="text-xs font-medium text-foreground">
                                                            {log.user}
                                                        </span>
                                                    </div>
                                                </td>
                                                <td className="p-4">
                                                    <div className="flex items-center gap-2 text-xs text-muted-foreground">
                                                        <Clock className="size-3.5" />
                                                        {displayTime(
                                                            log.created_at,
                                                            displayZone,
                                                            'full',
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </Card>

                        {!filtered.length && (
                            <EmptyState
                                title={
                                    term ? 'No matching logs' : 'No audit logs'
                                }
                                description={
                                    term
                                        ? 'Try a different action, target or user.'
                                        : 'Firewall events will appear here.'
                                }
                                icon={List}
                            />
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}

FirewallAudit.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[
            { title: 'Firewall', href: '#' },
            { title: 'Audit Log', href: '#' },
        ]}
    />
);
