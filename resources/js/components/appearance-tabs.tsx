import type { LucideIcon } from 'lucide-react';
import { Monitor, Moon, Sun } from 'lucide-react';
import type { HTMLAttributes, KeyboardEvent } from 'react';
import { useRef } from 'react';
import { Icon } from '@/components/ui/icon';
import type { Appearance } from '@/hooks/use-appearance';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

type AppearanceToggleTabProps = Omit<
    HTMLAttributes<HTMLDivElement>,
    'onChange'
> & {
    value?: Appearance;
    onChange?: (mode: Appearance) => void;
    disabled?: boolean;
};

const TABS: { value: Appearance; icon: LucideIcon; label: string }[] = [
    { value: 'light', icon: Sun, label: 'Light' },
    { value: 'dark', icon: Moon, label: 'Dark' },
    { value: 'system', icon: Monitor, label: 'System' },
];

export default function AppearanceToggleTab({
    className = '',
    value,
    onChange,
    disabled = false,
    ...props
}: AppearanceToggleTabProps) {
    const { appearance, updateAppearance } = useAppearance();
    const activeMode = value ?? appearance;
    const buttonRefs = useRef<(HTMLButtonElement | null)[]>([]);

    const handleSelect = (mode: Appearance) => {
        if (onChange) {
            onChange(mode);
        } else {
            updateAppearance(mode);
        }
    };

    const handleKeyDown = (
        event: KeyboardEvent<HTMLButtonElement>,
        index: number,
    ) => {
        if (disabled) {
            return;
        }

        let nextIndex: number | null = null;

        if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
            nextIndex = (index + 1) % TABS.length;
        } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
            nextIndex = (index - 1 + TABS.length) % TABS.length;
        } else if (event.key === 'Home') {
            nextIndex = 0;
        } else if (event.key === 'End') {
            nextIndex = TABS.length - 1;
        }

        if (nextIndex !== null) {
            event.preventDefault();
            handleSelect(TABS[nextIndex].value);
            buttonRefs.current[nextIndex]?.focus();
        }
    };

    return (
        <div
            role="radiogroup"
            aria-label="Color mode"
            className={cn(
                'inline-flex gap-1 rounded-lg border border-border bg-muted p-1',
                className,
            )}
            {...props}
        >
            {TABS.map(({ value: tabValue, icon, label }, index) => {
                const isActive = activeMode === tabValue;

                return (
                    <button
                        key={tabValue}
                        ref={(el) => {
                            buttonRefs.current[index] = el;
                        }}
                        type="button"
                        role="radio"
                        aria-checked={isActive}
                        tabIndex={isActive ? 0 : -1}
                        disabled={disabled}
                        onClick={() => handleSelect(tabValue)}
                        onKeyDown={(event) => handleKeyDown(event, index)}
                        className={cn(
                            'flex items-center rounded-md px-3.5 py-1.5 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:pointer-events-none disabled:opacity-50',
                            isActive
                                ? 'bg-card text-foreground shadow-xs'
                                : 'text-muted-foreground hover:bg-background/60 hover:text-foreground',
                        )}
                    >
                        <Icon iconNode={icon} className="-ml-1 h-4 w-4" />
                        <span className="ml-1.5">{label}</span>
                    </button>
                );
            })}
        </div>
    );
}
