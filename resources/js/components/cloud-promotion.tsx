import { usePage } from '@inertiajs/react';
import { ArrowRight, ArrowUpRight, Cloud, X } from 'lucide-react';
import { useSyncExternalStore } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    cloudLink,
    dismissPromotion,
    isDismissed,
    subscribeToDismissal,
} from '@/lib/cloud-promotion';
import type { SharedData } from '@/types';

const external = {
    target: '_blank',
    rel: 'noopener noreferrer',
    referrerPolicy: 'no-referrer',
} as const;
const accent = 'bg-amber-500/10 text-amber-800 dark:text-amber-300';

function useCloudOffer() {
    const { currentTeam, auth } = usePage<SharedData>().props;

    if (
        !auth?.user ||
        !currentTeam?.cloudPromotion ||
        (currentTeam.role !== 'owner' && currentTeam.role !== 'admin')
    ) {
        return null;
    }

    return {
        userId: auth.user.id,
        lowSpace: currentTeam.cloudPromotion === 'low-space',
    };
}

const descriptions = {
    dashboard:
        'Same monitoring features. We handle hosting, storage and updates.',
    storage:
        'The local application volume is at least 85% full. Review disk usage or explore managed storage with LaraOwl Cloud.',
    settings:
        'Get the same monitoring features with managed hosting, automatic updates and extra support. Eligible accounts can try Cloud for 14 days.',
};

type Placement = keyof typeof descriptions;

export function CloudPromotion({ placement }: { placement: Placement }) {
    const offer = useCloudOffer();

    if (!offer || (placement === 'storage' && !offer.lowSpace)) {
        return null;
    }

    if (placement === 'settings') {
        return <PromotionCard placement={placement} />;
    }

    return <DismissiblePromotion placement={placement} userId={offer.userId} />;
}

function DismissiblePromotion({
    placement,
    userId,
}: {
    placement: Exclude<Placement, 'settings'>;
    userId: number;
}) {
    const hidden = useSyncExternalStore(
        subscribeToDismissal,
        () => isDismissed(userId),
        () => true,
    );

    if (hidden) {
        return null;
    }

    return (
        <PromotionCard
            placement={placement}
            onDismiss={() => dismissPromotion(userId)}
        />
    );
}

function PromotionCard({
    placement,
    onDismiss,
}: {
    placement: Placement;
    onDismiss?: () => void;
}) {
    return (
        <aside
            aria-label="LaraOwl Cloud"
            className="@container rounded-3xl border border-border bg-card text-card-foreground"
        >
            <div className="relative flex flex-col gap-4 p-5 @3xl:flex-row @3xl:items-center @3xl:gap-6 @3xl:px-6">
                <div className="flex min-w-0 flex-1 items-start gap-3">
                    <div
                        className={`grid size-10 shrink-0 place-items-center rounded-2xl ${accent}`}
                    >
                        <Cloud className="size-5" aria-hidden />
                    </div>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2 pr-9 @3xl:pr-0">
                            <h2 className="font-semibold tracking-tight">
                                {placement === 'settings'
                                    ? 'Managed hosting with LaraOwl Cloud'
                                    : 'LaraOwl Cloud'}
                            </h2>
                            {placement !== 'settings' && (
                                <Badge className={accent}>14 days free</Badge>
                            )}
                        </div>
                        <p className="mt-1 max-w-prose text-sm leading-relaxed text-muted-foreground">
                            {descriptions[placement]}
                        </p>
                    </div>
                </div>
                <div className="grid gap-2.5 @min-[21rem]:grid-cols-[1fr_auto] @sm:flex @sm:pl-[3.25rem] @3xl:pl-0">
                    <Button
                        asChild
                        size="lg"
                        className="h-11 gap-2 rounded-xl border-amber-600/20 bg-[#ffbd5b] font-semibold text-neutral-950 shadow-xs hover:bg-[#ffca79] focus-visible:ring-amber-500/50 motion-reduce:transition-none @3xl:h-10"
                    >
                        <a
                            {...external}
                            href={cloudLink(placement)}
                            aria-label="Start free trial of LaraOwl Cloud for 14 days"
                        >
                            Start free trial
                            <ArrowRight
                                className="motion-safe:transition-transform motion-safe:group-hover/button:translate-x-0.5"
                                aria-hidden
                            />
                        </a>
                    </Button>
                    <Button
                        asChild
                        variant="outline"
                        size="lg"
                        className="h-11 gap-2 rounded-xl border-foreground/15 bg-transparent text-foreground/85 hover:border-foreground/30 hover:bg-foreground/5 motion-reduce:transition-none @3xl:h-10"
                    >
                        <a {...external} href={cloudLink(placement, 'details')}>
                            Learn more
                            <ArrowUpRight
                                className="size-3.5 text-muted-foreground"
                                aria-hidden
                            />
                        </a>
                    </Button>
                </div>
                {onDismiss && (
                    <Button
                        type="button"
                        size="icon-lg"
                        variant="ghost"
                        className="absolute top-2 right-2 size-11 rounded-full text-muted-foreground hover:bg-foreground/10 hover:text-foreground @3xl:static @3xl:-mr-2 @3xl:-ml-2 @3xl:size-10"
                        aria-label="Dismiss Cloud suggestions"
                        onClick={onDismiss}
                    >
                        <X aria-hidden />
                    </Button>
                )}
            </div>
        </aside>
    );
}
