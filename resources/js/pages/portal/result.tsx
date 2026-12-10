import { Head } from '@inertiajs/react';

type Props = {
    tenantName: string;
    success: boolean;
    message: string;
    receiptNo?: string | null;
    voucherCodes: string[];
    linkLogin?: string | null;
    linkOrig?: string | null;
};

export default function PortalResult({
    tenantName,
    success,
    message,
    receiptNo,
    voucherCodes,
    linkLogin,
    linkOrig,
}: Props) {
    return (
        <>
            <Head title={success ? 'Ticket ready' : 'Payment issue'} />
            <main className="mx-auto flex min-h-screen w-full max-w-md flex-col items-center justify-center bg-background p-4 text-center text-foreground">
                <h1 className="text-2xl font-bold">{tenantName}</h1>
                <p
                    className={`mt-3 rounded-lg p-4 text-sm ${
                        success
                            ? 'bg-green-500/10 text-green-700 dark:text-green-300'
                            : 'bg-destructive/10 text-destructive'
                    } w-full`}
                >
                    {message}
                </p>

                {receiptNo ? (
                    <p className="mt-3 text-sm text-muted-foreground">
                        Receipt: {receiptNo}
                    </p>
                ) : null}

                {voucherCodes.length > 0 ? (
                    <div className="mt-4 w-full space-y-2">
                        <p className="text-sm font-medium">
                            Your ticket code(s) — use on the Wi-Fi login page:
                        </p>
                        {voucherCodes.map((code) => (
                            <p
                                key={code}
                                className="rounded-md border py-3 font-mono text-xl font-bold tracking-widest"
                            >
                                {code}
                            </p>
                        ))}
                        {linkLogin ? (
                            <form
                                method="post"
                                action={linkLogin}
                                className="pt-2"
                            >
                                <input
                                    type="hidden"
                                    name="username"
                                    value={voucherCodes[0]}
                                />
                                <input
                                    type="hidden"
                                    name="password"
                                    value={voucherCodes[0]}
                                />
                                <button
                                    type="submit"
                                    className="w-full rounded-md bg-primary py-3 font-medium text-primary-foreground"
                                >
                                    Connect now
                                </button>
                            </form>
                        ) : null}
                    </div>
                ) : null}

                {linkOrig ? (
                    <a
                        href={linkOrig}
                        className="mt-4 text-sm text-primary underline"
                    >
                        Continue to where you were
                    </a>
                ) : null}
            </main>
        </>
    );
}
