import { usePage } from '@inertiajs/react';
import { AlertInbox } from '@/components/alert-inbox';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { GlobalSearch } from '@/components/global-search';
import { TimeFilter } from '@/components/time-filter';
import { SidebarTrigger } from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs: providedBreadcrumbs,
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { props, component }: any = usePage();
    const project = props.currentProject;
    const base =
        project?.slug && props.currentTeam?.slug
            ? '/' + props.currentTeam.slug + '/' + project.slug
            : null;
    const breadcrumbs =
        providedBreadcrumbs && providedBreadcrumbs.length > 0
            ? providedBreadcrumbs
            : props.breadcrumbs || [];

    return (
        <header className="sticky top-0 z-50 flex h-16 shrink-0 items-center justify-between gap-2 border-b border-border bg-background/80 px-3 backdrop-blur-md transition-all md:px-6">
            <div className="flex min-w-0 items-center gap-2 md:gap-4 [&_[data-slot=breadcrumb-page]]:truncate [&_li]:min-w-0 [&_nav]:min-w-0 [&_ol]:flex-nowrap">
                <Tooltip>
                    <TooltipTrigger asChild>
                        <SidebarTrigger className="-ml-1" />
                    </TooltipTrigger>
                    <TooltipContent side="bottom" align="start">
                        Toggle Sidebar (Ctrl/⌘ + B)
                    </TooltipContent>
                </Tooltip>
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="flex shrink-0 items-center gap-1.5 md:gap-3">
                {base &&
                    !component.startsWith('cloud/') &&
                    component !== 'dashboard/insights' &&
                    ![
                        'projects/issues/index',
                        'projects/issues/show',
                        'projects/records/show',
                        'projects/settings/index',
                    ].includes(component) &&
                    component !== 'projects/flows/show' &&
                    !(
                        component === 'dashboard/explore' &&
                        props.mode === 'inbox'
                    ) && (
                        <TimeFilter
                            key={[props.period, props.from, props.to].join(':')}
                        />
                    )}
                {base && (
                    <GlobalSearch
                        key={'search' + base}
                        base={base}
                        project={project.name}
                        range={{
                            period: props.period || '24h',
                            from: props.from,
                            to: props.to,
                        }}
                    />
                )}
                {base && (
                    <AlertInbox
                        key={'alerts' + base}
                        base={base}
                        project={project.name}
                    />
                )}
            </div>
        </header>
    );
}
