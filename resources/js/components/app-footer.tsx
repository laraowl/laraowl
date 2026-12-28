import { usePage } from '@inertiajs/react';
import { Copy, ExternalLink, Heart } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import type { SharedData } from '@/types';

export function AppFooter() {
    const { version } = usePage<SharedData>().props;
    const [copied, setCopied] = useState<string | null>(null);

    const donationOptions = [
        {
            label: 'USDT (BEP20)',
            value: '0x73e253b2c49d4b29c074011bdf91db0c028b1185',
        },
        {
            label: 'USDT (ERC20)',
            value: '0x73e253b2c49d4b29c074011bdf91db0c028b1185',
        },
        {
            label: 'USDT (TRC20)',
            value: 'TTTkNPPDAzsEZdqbSruWTh4doYsfy1kg6V',
        },
        { label: 'Binance ID', value: '802109141' },
    ];

    const copyDonationAddress = (value: string) => {
        navigator.clipboard.writeText(value).then(() => {
            setCopied(value);
            window.setTimeout(() => setCopied(null), 2000);
        });
    };

    return (
        <footer className="mt-auto border-t border-border/50 px-6 py-4 md:px-8">
            <div className="mx-auto flex w-full max-w-7xl flex-wrap items-center justify-between gap-4 text-xs text-muted-foreground">
                <span>LaraOwl v{version}</span>
                <div className="flex flex-wrap items-center gap-4">
                    <a
                        href="https://docs.laraowl.com/"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="inline-flex items-center gap-1.5 transition-colors hover:text-foreground"
                    >
                        Documentation
                        <ExternalLink className="size-3" aria-hidden="true" />
                    </a>
                    <a
                        href="https://github.com/laraowl/laraowl/releases"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="inline-flex items-center gap-1.5 transition-colors hover:text-foreground"
                    >
                        Releases
                        <ExternalLink className="size-3" aria-hidden="true" />
                    </a>
                    <Dialog>
                        <DialogTrigger asChild>
                            <Button
                                variant="link"
                                size="sm"
                                className="h-auto gap-1.5 p-0 text-xs text-muted-foreground hover:text-foreground"
                            >
                                <Heart className="size-3" />
                                Support LaraOwl
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogHeader>
                                <DialogTitle>Support LaraOwl</DialogTitle>
                                <DialogDescription>
                                    Your support helps keep LaraOwl open source
                                    and maintained.
                                </DialogDescription>
                            </DialogHeader>
                            <div className="space-y-3">
                                {donationOptions.map((option) => (
                                    <div
                                        key={option.label}
                                        className="space-y-1.5"
                                    >
                                        <div className="text-xs font-medium text-muted-foreground">
                                            {option.label}
                                        </div>
                                        <div className="flex items-center gap-2 rounded-lg border border-border bg-muted/40 p-2">
                                            <code className="min-w-0 flex-1 truncate text-xs">
                                                {option.value}
                                            </code>
                                            <Button
                                                variant="ghost"
                                                size="icon-sm"
                                                aria-label={`Copy ${option.label}`}
                                                onClick={() =>
                                                    copyDonationAddress(
                                                        option.value,
                                                    )
                                                }
                                            >
                                                <Copy className="size-3.5" />
                                            </Button>
                                        </div>
                                        {copied === option.value && (
                                            <div className="text-[11px] text-emerald-500">
                                                Copied
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </DialogContent>
                    </Dialog>
                </div>
            </div>
        </footer>
    );
}
