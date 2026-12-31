import { Form, Head, Link, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import {
    ContinueWithGoogle,
    ContinueWithGoogleDivider,
} from '@/components/continue-with-google';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import TeamInvitationAlert from '@/components/team-invitation-alert';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { register } from '@/routes';
import { redirect as googleRedirect } from '@/routes/google';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import type { TeamInvitationContext } from '@/types';

type Props = {
    status?: string;
    canResetPassword: boolean;
    canLoginWithGoogle: boolean;
    teamInvitation?: TeamInvitationContext | null;
};

export default function Login({
    status,
    canResetPassword,
    canLoginWithGoogle,
    teamInvitation,
}: Props) {
    const { registrationOpen, errors: pageErrors } = usePage().props;
    const [showPasswordStep, setShowPasswordStep] = useState(false);
    const emailInputRef = useRef<HTMLInputElement>(null);
    const passwordInputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (showPasswordStep) {
            passwordInputRef.current?.focus();
        }
    }, [showPasswordStep]);

    function continueWithEmail(): void {
        if (!emailInputRef.current?.reportValidity()) {
            return;
        }

        setShowPasswordStep(true);
    }

    function handleEmailKeyDown(event: KeyboardEvent<HTMLInputElement>): void {
        if (event.key === 'Enter') {
            event.preventDefault();
            continueWithEmail();
        }
    }

    return (
        <>
            <Head title="Log in" />

            {teamInvitation && (
                <TeamInvitationAlert
                    invitation={teamInvitation}
                    action="Log in"
                />
            )}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        {canLoginWithGoogle && (
                            <>
                                <div className="grid gap-2">
                                    {/* Same tabIndex as the email field; DOM order keeps it first. */}
                                    <ContinueWithGoogle
                                        href={googleRedirect.url({
                                            query: {
                                                invitation:
                                                    teamInvitation?.code,
                                            },
                                        })}
                                        tabIndex={1}
                                    />
                                    <InputError
                                        message={pageErrors.google}
                                        data-test="google-error"
                                    />
                                </div>

                                <ContinueWithGoogleDivider />
                            </>
                        )}

                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    required
                                    ref={emailInputRef}
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete="email"
                                    placeholder="email@example.com"
                                    onKeyDown={handleEmailKeyDown}
                                />
                                <InputError message={errors.email} />
                            </div>

                            {!showPasswordStep ? (
                                <Button
                                    type="button"
                                    className="mt-4 w-full"
                                    tabIndex={2}
                                    onClick={continueWithEmail}
                                    data-test="continue-with-email-button"
                                >
                                    Continue with email
                                </Button>
                            ) : (
                                <motion.div
                                    className="grid gap-6"
                                    data-test="login-password-step"
                                    initial={{ opacity: 0, y: 10 }}
                                    animate={{ opacity: 1, y: 0 }}
                                    transition={{
                                        duration: 0.24,
                                        ease: 'easeOut',
                                    }}
                                >
                                    <div className="grid gap-2">
                                        <div className="flex items-center">
                                            <Label htmlFor="password">
                                                Password
                                            </Label>
                                            {canResetPassword && (
                                                <TextLink
                                                    href={request()}
                                                    className="ml-auto text-sm"
                                                    tabIndex={3}
                                                >
                                                    Forgot password?
                                                </TextLink>
                                            )}
                                        </div>
                                        <PasswordInput
                                            id="password"
                                            name="password"
                                            required
                                            ref={passwordInputRef}
                                            tabIndex={2}
                                            autoComplete="current-password"
                                            placeholder="Password"
                                        />
                                        <InputError message={errors.password} />
                                    </div>

                                    <div className="flex items-center space-x-3">
                                        <Checkbox
                                            id="remember"
                                            name="remember"
                                            tabIndex={4}
                                        />
                                        <Label htmlFor="remember">
                                            Remember me
                                        </Label>
                                    </div>

                                    <Button
                                        type="submit"
                                        className="mt-4 w-full"
                                        tabIndex={5}
                                        disabled={processing}
                                        data-test="login-button"
                                    >
                                        {processing && <Spinner />}
                                        Log in
                                    </Button>
                                </motion.div>
                            )}
                        </div>

                        {/* Invitees often have no account yet, so give sign-up a full button, even on a closed instance. */}
                        {teamInvitation ? (
                            <div className="grid gap-3 text-center text-sm text-muted-foreground">
                                <p>Don't have an account yet?</p>
                                <Button
                                    variant="outline"
                                    className="w-full"
                                    render={
                                        <Link
                                            href={register({
                                                query: {
                                                    invitation:
                                                        teamInvitation.code,
                                                },
                                            })}
                                        />
                                    }
                                    data-test="invitation-register-button"
                                    tabIndex={5}
                                >
                                    Create an account
                                </Button>
                            </div>
                        ) : (
                            registrationOpen && (
                                <div className="text-center text-sm text-muted-foreground">
                                    Don't have an account?{' '}
                                    <TextLink
                                        href={register()}
                                        data-test="register-link"
                                        tabIndex={5}
                                    >
                                        Sign up
                                    </TextLink>
                                </div>
                            )
                        )}
                    </>
                )}
            </Form>

            {status && (
                <div className="mb-4 text-center text-sm font-medium text-green-600">
                    {status}
                </div>
            )}
        </>
    );
}

Login.layout = {
    title: 'Log in to your account',
    description: 'Enter your email and password below to log in',
};
