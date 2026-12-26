import { Link } from '@inertiajs/react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { NavItem } from '@/types';

export function NavMain({
    items = [],
    label,
}: {
    items: NavItem[];
    label?: string;
}) {
    const { isCurrentUrl } = useCurrentUrl();
    const active = (item: NavItem) => item.isActive ?? isCurrentUrl(item.href);

    return (
        <SidebarGroup className="p-0">
            {label && (
                <SidebarGroupLabel className="hidden text-[9px] font-bold tracking-widest text-foreground/20 uppercase group-data-[collapsible=icon]:hidden">
                    {label}
                </SidebarGroupLabel>
            )}
            <SidebarMenu>
                {items.map((item) => (
                    <SidebarMenuItem key={item.title}>
                        <SidebarMenuButton
                            asChild
                            isActive={active(item)}
                            tooltip={{ children: item.title }}
                            className={`group/menu-item transition-all duration-200 ${
                                active(item)
                                    ? 'bg-sidebar-accent font-bold text-sidebar-accent-foreground'
                                    : 'text-sidebar-foreground/60 hover:bg-sidebar-accent/60 hover:text-sidebar-foreground'
                            } `}
                        >
                            <Link
                                href={item.href}
                                prefetch
                                className="flex items-center gap-3"
                            >
                                {item.icon && (
                                    <item.icon
                                        className={`size-4 transition-transform duration-200 group-hover/menu-item:scale-110 ${active(item) ? 'text-foreground' : 'text-foreground/40'}`}
                                    />
                                )}
                                <span className="tracking-tight">
                                    {item.title}
                                </span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                ))}
            </SidebarMenu>
        </SidebarGroup>
    );
}
