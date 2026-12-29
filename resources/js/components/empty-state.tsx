import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { Ghost, LoaderCircle } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';

interface EmptyStateProps {
    title: string;
    description: string;
    icon?: LucideIcon;
    action?: {
        label: string;
        href: string;
    };
}

export function EmptyState({
    title,
    description,
    icon = Ghost,
    action,
}: EmptyStateProps) {
    return (
        <div
            role="status"
            className="flex min-w-0 flex-col items-center justify-center rounded-2xl border border-border bg-card px-4 py-7 text-center wrap-anywhere backdrop-blur-sm sm:p-12"
        >
            <div className="relative mb-6">
                <div className="absolute inset-0 rounded-full bg-muted blur-2xl" />
                <div className="relative flex size-16 items-center justify-center rounded-2xl border border-border bg-muted shadow-2xl">
                    <Icon
                        iconNode={icon}
                        className="size-8 text-muted-foreground"
                    />
                </div>
            </div>
            <h3 className="mb-2 text-xl font-bold tracking-tight text-foreground uppercase">
                {title}
            </h3>
            <p className="max-w-[280px] text-sm leading-relaxed text-muted-foreground">
                {description}
            </p>
            {action && (
                <Button
                    asChild
                    variant="outline"
                    className="mt-8 h-9 border-border px-6 text-[10px] font-bold tracking-wider text-foreground uppercase transition-all hover:bg-muted active:scale-95"
                >
                    <Link href={action.href}>{action.label}</Link>
                </Button>
            )}
        </div>
    );
}

export function LoadingState({ label }: { label: string }) {
    return (
        <div
            className="flex items-center justify-center gap-2 p-5 text-sm text-muted-foreground"
            role="status"
        >
            <LoaderCircle
                aria-hidden
                className="size-4 motion-safe:animate-spin"
            />
            {label}
        </div>
    );
}

export function EmptyRows({ filtered = false }: { filtered?: boolean }) {
    return (
        <tr>
            <td
                colSpan={100}
                className="p-6 text-center text-sm text-muted-foreground"
            >
                <span role="status">
                    {filtered
                        ? 'No matches on this page. Try a different filter.'
                        : 'No records in this period. Try a wider time range.'}
                </span>
            </td>
        </tr>
    );
}
