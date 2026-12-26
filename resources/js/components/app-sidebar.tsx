import { Link, usePage } from '@inertiajs/react';

import {
    LayoutGrid,
    ChartNoAxesCombined,
    Workflow,
    HardDrive,
    Tags,
    AlertCircle,
    Activity,
    Repeat,
    Terminal,
    Calendar,
    Zap,
    Search,
    Bell,
    Mail,
    Database,
    ExternalLink,
    Users,
    FileText,
    Settings,
    Globe,
    Shield,
    Lock as LockIcon,
} from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
} from '@/components/ui/sidebar';
import { WorkspaceSwitcher } from '@/components/workspace-switcher';
import type { PageProps } from '@/types';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const { props } = usePage<PageProps>();
    const canManageProject =
        props.currentTeam?.role === 'owner' ||
        props.currentTeam?.role === 'admin';
    const teamSlug = props.currentTeam?.slug || '';

    const projects = (props as any).projects || [];
    const currentProject = (props as any).currentProject;
    const projectSlug =
        currentProject?.slug || (projects.length > 0 ? projects[0].slug : '');

    const currentPeriod = (props as any).period || '1h';
    const from = (props as any).from;
    const to = (props as any).to;

    const withPeriod = (url: string) => {
        if (!url || url === '#' || url.startsWith('http')) {
            return url;
        }

        const [base, query] = url.split('?');
        const searchParams = new URLSearchParams(query || '');

        searchParams.set('period', currentPeriod);

        if (from) {
            searchParams.set('from', from);
        }

        if (to) {
            searchParams.set('to', to);
        }

        return `${base}?${searchParams.toString()}`;
    };

    const dashboardUrl = projectSlug
        ? withPeriod(`/${teamSlug}/${projectSlug}/dashboard`)
        : teamSlug
          ? `/${teamSlug}/projects/create`
          : '/';

    const activityNavItems: NavItem[] = [
        {
            title: 'Requests',
            href: withPeriod(`/${teamSlug}/${projectSlug}/requests`),
            icon: Activity,
        },
        {
            title: 'Flows',
            href: withPeriod(`/${teamSlug}/${projectSlug}/flows`),
            icon: Workflow,
        },
        {
            title: 'Jobs',
            href: withPeriod(`/${teamSlug}/${projectSlug}/jobs`),
            icon: Repeat,
        },
        {
            title: 'Commands',
            href: withPeriod(`/${teamSlug}/${projectSlug}/commands`),
            icon: Terminal,
        },
        {
            title: 'Scheduled Tasks',
            href: withPeriod(`/${teamSlug}/${projectSlug}/scheduled-tasks`),
            icon: Calendar,
        },
        {
            title: 'Exceptions',
            href: withPeriod(`/${teamSlug}/${projectSlug}/exceptions`),
            icon: Zap,
        },
        {
            title: 'Queries',
            href: withPeriod(`/${teamSlug}/${projectSlug}/queries`),
            icon: Search,
        },
        {
            title: 'Notifications',
            href: withPeriod(`/${teamSlug}/${projectSlug}/notifications`),
            icon: Bell,
        },
        {
            title: 'Mail',
            href: withPeriod(`/${teamSlug}/${projectSlug}/mail`),
            icon: Mail,
        },
        {
            title: 'Cache',
            href: withPeriod(`/${teamSlug}/${projectSlug}/cache`),
            icon: Database,
        },
        {
            title: 'Outgoing Requests',
            href: withPeriod(`/${teamSlug}/${projectSlug}/outgoing-requests`),
            icon: ExternalLink,
        },
    ];

    const uptimeEnabled = currentProject?.uptime_monitoring_enabled ?? true;

    const monitoringNavItems: NavItem[] = [
        {
            title: 'Users',
            href: withPeriod(`/${teamSlug}/${projectSlug}/users`),
            icon: Users,
        },
        ...(uptimeEnabled
            ? [
                  {
                      title: 'Uptime',
                      href: withPeriod(`/${teamSlug}/${projectSlug}/uptime`),
                      icon: Globe,
                  },
              ]
            : []),
        {
            title: 'Custom events',
            href: withPeriod(`/${teamSlug}/${projectSlug}/events`),
            icon: Tags,
        },
        {
            title: 'Logs',
            href: withPeriod(`/${teamSlug}/${projectSlug}/logs`),
            icon: FileText,
        },
        {
            title: 'Storage analytics',
            href: withPeriod(`/${teamSlug}/${projectSlug}/storage`),
            icon: HardDrive,
        },
    ];

    const securityNavItems: NavItem[] = [
        {
            title: 'Security',
            href: withPeriod(`/${teamSlug}/${projectSlug}/security`),
            icon: Shield,
        },
    ];

    if (canManageProject) {
        securityNavItems.push({
            title: 'Firewall',
            href: withPeriod(`/${teamSlug}/${projectSlug}/firewall`),
            icon: LockIcon,
            items: [
                {
                    title: 'Overview',
                    href: withPeriod(`/${teamSlug}/${projectSlug}/firewall`),
                },
                {
                    title: 'Traffic',
                    href: withPeriod(
                        `/${teamSlug}/${projectSlug}/firewall/traffic`,
                    ),
                },
                {
                    title: 'Rules',
                    href: withPeriod(
                        `/${teamSlug}/${projectSlug}/firewall/rules`,
                    ),
                },
                {
                    title: 'Audit Log',
                    href: withPeriod(
                        `/${teamSlug}/${projectSlug}/firewall/audit`,
                    ),
                },
            ],
        });
    }

    return (
        <Sidebar
            collapsible="icon"
            variant="inset"
            className="border-r border-sidebar-border bg-sidebar"
        >
            <SidebarHeader className="gap-2.5 px-2 pt-2 pb-3">
                <Link
                    href={dashboardUrl}
                    prefetch
                    aria-label={props.name}
                    className="flex h-9 min-w-0 items-center gap-2.5 rounded-[10px] px-2 text-base font-bold tracking-tight outline-none group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0 focus-visible:ring-2 focus-visible:ring-sidebar-ring"
                >
                    <AppLogoIcon
                        alt=""
                        className="size-8 shrink-0 rounded-[9px] bg-neutral-900 object-contain p-0.5"
                    />
                    <span className="truncate group-data-[collapsible=icon]:hidden">
                        {props.name}
                    </span>
                </Link>
                <WorkspaceSwitcher />
            </SidebarHeader>

            <SidebarContent className="px-2 group-data-[collapsible=icon]:overflow-y-auto">
                <div className="space-y-4">
                    <NavMain
                        items={[
                            {
                                title: 'Dashboard',
                                href: dashboardUrl,
                                icon: LayoutGrid,
                            },
                            {
                                title: 'Issues',
                                href: withPeriod(
                                    `/${teamSlug}/${projectSlug}/issues`,
                                ),
                                icon: AlertCircle,
                            },
                            {
                                title: 'Insights',
                                href: `/${teamSlug}/${projectSlug}/insights`,
                                icon: ChartNoAxesCombined,
                            },
                        ]}
                        label="Platform"
                    />

                    <NavMain items={activityNavItems} label="Activity" />

                    <NavMain items={securityNavItems} label="Security" />

                    <NavMain items={monitoringNavItems} label="Monitoring" />

                    {projectSlug && (
                        <NavMain
                            items={[
                                {
                                    title: 'Project Settings',
                                    href: `/${teamSlug}/${projectSlug}/settings${canManageProject ? '' : '?tab=alerts&section=preferences'}`,
                                    icon: Settings,
                                },
                            ]}
                            label="Settings"
                        />
                    )}
                </div>
            </SidebarContent>

            <SidebarFooter className="mx-2 shrink-0 border-t border-sidebar-border px-0 pt-2 pb-1">
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
