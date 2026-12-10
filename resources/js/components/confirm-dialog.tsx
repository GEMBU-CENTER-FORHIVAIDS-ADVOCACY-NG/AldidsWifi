import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useState,
    type ReactNode,
} from 'react';
import { Button } from '@/components/ui/button';

export type ConfirmOptions = {
    title?: string;
    message: string;
    confirmLabel?: string;
    cancelLabel?: string;
    destructive?: boolean;
};

type ConfirmFn = (options: ConfirmOptions) => Promise<boolean>;

const ConfirmContext = createContext<ConfirmFn>(async () => false);

/**
 * Promise-based confirmation modal. Usage:
 *   const confirm = useConfirm();
 *   if (!(await confirm({ message: 'Delete?', destructive: true }))) return;
 */
export function useConfirm(): ConfirmFn {
    return useContext(ConfirmContext);
}

export function ConfirmProvider({ children }: { children: ReactNode }) {
    const [pending, setPending] = useState<{
        options: ConfirmOptions;
        resolve: (value: boolean) => void;
    } | null>(null);

    const confirm = useCallback<ConfirmFn>(
        (options) =>
            new Promise<boolean>((resolve) => {
                setPending((previous) => {
                    previous?.resolve(false);
                    return { options, resolve };
                });
            }),
        [],
    );

    const answer = useCallback(
        (value: boolean) => {
            pending?.resolve(value);
            setPending(null);
        },
        [pending],
    );

    useEffect(() => {
        if (!pending) return;
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape') answer(false);
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [pending, answer]);

    return (
        <ConfirmContext.Provider value={confirm}>
            {children}
            {pending ? (
                <div
                    className="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-label={pending.options.title ?? 'Please confirm'}
                    onClick={() => answer(false)}
                >
                    <div
                        className="w-full max-w-md rounded-lg border bg-card p-6 text-card-foreground shadow-lg"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h2 className="text-lg font-semibold">
                            {pending.options.title ?? 'Please confirm'}
                        </h2>
                        <p className="mt-2 text-sm whitespace-pre-line text-muted-foreground">
                            {pending.options.message}
                        </p>
                        <div className="mt-6 flex justify-end gap-2">
                            <Button
                                variant="outline"
                                onClick={() => answer(false)}
                                autoFocus
                            >
                                {pending.options.cancelLabel ?? 'Cancel'}
                            </Button>
                            <Button
                                variant={
                                    pending.options.destructive
                                        ? 'destructive'
                                        : 'default'
                                }
                                onClick={() => answer(true)}
                            >
                                {pending.options.confirmLabel ?? 'Confirm'}
                            </Button>
                        </div>
                    </div>
                </div>
            ) : null}
        </ConfirmContext.Provider>
    );
}
