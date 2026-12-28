import { Link } from '@inertiajs/react';
import { Copy, Terminal } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';

const installs = {
    PHP: 'composer require laraowl/client',
    Go: 'go get github.com/laraowl/laraowl-go/laravel',
    Rust: 'cargo add laraowl',
};

export function SdkSetup() {
    const [sdk, select] = useState<keyof typeof installs>('PHP');
    const [feedback, set] = useState('');
    const command = installs[sdk];

    return (
        <div className="min-w-0 space-y-2">
            <div
                role="group"
                aria-label="Client SDK"
                className="flex w-fit gap-1 rounded-lg border bg-background/50 p-1"
            >
                {(Object.keys(installs) as (keyof typeof installs)[]).map(
                    (name) => (
                        <Button
                            key={name}
                            type="button"
                            size="sm"
                            variant={name === sdk ? 'secondary' : 'ghost'}
                            aria-pressed={name === sdk}
                            onClick={() => {
                                select(name);
                                set('');
                            }}
                        >
                            {name}
                        </Button>
                    ),
                )}
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <code className="min-w-0 flex-1 rounded-lg border bg-muted px-3 py-2 text-xs break-all select-all">
                    {command}
                </code>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={async () => {
                        try {
                            await navigator.clipboard.writeText(command);
                            set('Copied');
                        } catch {
                            set('Select the command and copy manually.');
                        }
                    }}
                >
                    Copy
                </Button>
            </div>
            <p role="status" className="text-xs text-muted-foreground">
                {feedback}
            </p>
            <p className="text-xs text-muted-foreground">
                Set LARAOWL_SERVER_URL to your server and LARAOWL_TOKEN to your
                private key.{' '}
                {sdk === 'PHP'
                    ? 'Refresh Laravel config.'
                    : sdk === 'Go'
                      ? 'Register owlweb.InstallFromEnv(&options) at startup.'
                      : 'Call laraowl::run(builder) instead of builder.run().'}{' '}
                Visit a route to verify delivery.
            </p>
        </div>
    );
}

export function SdkSetupCard({
    hasKey,
    serverUrl,
    settings,
}: {
    hasKey: boolean;
    serverUrl: string;
    settings: string;
}) {
    const [feedback, setFeedback] = useState('');

    async function copyUrl() {
        try {
            await navigator.clipboard.writeText(serverUrl);
            setFeedback('Copied');
        } catch {
            setFeedback('Select and copy manually');
        }
    }

    return (
        <Card className="min-w-0 justify-center py-0 shadow-2xl lg:col-span-8">
            <CardContent className="min-w-0 space-y-4 p-5 sm:p-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="flex items-center gap-2 font-semibold">
                        <Terminal className="size-4 text-muted-foreground" />
                        Install the client SDK
                    </h3>
                    <Link
                        href={settings}
                        className="text-xs font-medium underline underline-offset-4"
                    >
                        {hasKey ? 'Manage ingest keys' : 'Create an ingest key'}
                    </Link>
                </div>
                <SdkSetup />
                <div className="flex flex-wrap items-center gap-2 border-t pt-3 text-xs">
                    <span className="text-muted-foreground">Server URL</span>
                    <code className="min-w-0 break-all select-all">
                        {serverUrl}
                    </code>
                    <Button
                        size="xs"
                        variant="ghost"
                        className="ml-auto"
                        onClick={copyUrl}
                        aria-label="Copy server URL"
                    >
                        <Copy />
                        <span role="status">{feedback || 'Copy URL'}</span>
                    </Button>
                </div>
            </CardContent>
        </Card>
    );
}
