import { Form, Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    const form = useForm({ code: '' });

    const codeSent =
        status === 'verification-link-sent' ||
        status === 'verification-otp-sent';

    const submitCode = (code: string) => {
        if (/^\d{6}$/.test(code)) {
            form.post('/email/verification-otp', {
                preserveScroll: true,
            });
        }
    };

    return (
        <>
            <Head title="Email verification" />

            {codeSent && (
                <div className="mb-4 text-center text-sm font-medium text-green-600 dark:text-green-400">
                    A new verification code has been sent to the email address
                    you provided during registration.
                </div>
            )}

            <form
                className="space-y-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/email/verification-otp');
                }}
            >
                <div className="grid gap-2">
                    <Label htmlFor="code">6-digit verification code</Label>
                    <Input
                        id="code"
                        name="code"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        maxLength={6}
                        placeholder="000000"
                        value={form.data.code}
                        onChange={(e) => {
                            const value = e.target.value
                                .replace(/\D/g, '')
                                .slice(0, 6);
                            form.setData('code', value);
                            submitCode(value);
                        }}
                        autoFocus
                        className="text-center font-mono text-2xl tracking-[0.4em]"
                    />
                    <InputError message={form.errors.code} />
                    <p className="text-center text-xs text-muted-foreground">
                        Enter the code we emailed you — it expires in 10
                        minutes.
                    </p>
                </div>

                <Button
                    type="submit"
                    className="w-full"
                    disabled={form.processing || form.data.code.length < 6}
                >
                    {form.processing && <Spinner />}
                    Verify email
                </Button>
            </form>

            <Form {...send.form()} className="mt-6 space-y-6 text-center">
                {({ processing }) => (
                    <>
                        <Button disabled={processing} variant="secondary">
                            {processing && <Spinner />}
                            Resend code
                        </Button>

                        <TextLink
                            href={logout()}
                            className="mx-auto block text-sm"
                        >
                            Log out
                        </TextLink>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    title: 'Verify your email',
    description:
        'Enter the 6-digit code we just emailed to you to finish setting up your account.',
};
