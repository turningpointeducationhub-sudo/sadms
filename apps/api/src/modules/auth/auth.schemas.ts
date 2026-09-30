import { z } from 'zod';

/**
 * Auth request contracts.
 *
 * `identifier` accepts either an email address or a 10-digit Indian mobile
 * number. Field staff overwhelmingly remember their phone number, not the
 * email address an admin created for them, so forcing email-only login would
 * generate constant password-reset requests.
 */
export const loginSchema = z.object({
  identifier: z
    .string()
    .trim()
    .min(1, 'Enter your email address or mobile number.')
    .max(191),
  password: z.string().min(1, 'Enter your password.').max(128),
  /** Optional: pins the login to a specific organisation. */
  tenantSlug: z.string().trim().max(80).optional(),
});

export const refreshSchema = z.object({
  refreshToken: z.string().optional(),
});

export const changePasswordSchema = z
  .object({
    currentPassword: z.string().min(1, 'Enter your current password.').max(128),
    newPassword: z.string().min(10, 'New password must be at least 10 characters.').max(128),
    passwordConfirmation: z.string().max(128),
  })
  .refine((data) => data.newPassword === data.passwordConfirmation, {
    message: 'The two passwords do not match.',
    path: ['passwordConfirmation'],
  })
  .refine((data) => data.newPassword !== data.currentPassword, {
    message: 'The new password must be different from your current one.',
    path: ['newPassword'],
  });

export const forgotPasswordSchema = z.object({
  identifier: z.string().trim().min(1).max(191),
});

export const resetPasswordSchema = z
  .object({
    token: z.string().min(20, 'Invalid or expired reset link.'),
    newPassword: z.string().min(10, 'Password must be at least 10 characters.').max(128),
    passwordConfirmation: z.string().max(128),
  })
  .refine((data) => data.newPassword === data.passwordConfirmation, {
    message: 'The two passwords do not match.',
    path: ['passwordConfirmation'],
  });

export type LoginInput = z.infer<typeof loginSchema>;
export type ChangePasswordInput = z.infer<typeof changePasswordSchema>;
export type ForgotPasswordInput = z.infer<typeof forgotPasswordSchema>;
export type ResetPasswordInput = z.infer<typeof resetPasswordSchema>;

export function isEmail(identifier: string): boolean {
  return identifier.includes('@');
}

export function normaliseIdentifier(identifier: string): string {
  const trimmed = identifier.trim();

  return isEmail(trimmed) ? trimmed.toLowerCase() : trimmed.replace(/\D/g, '').slice(-10);
}
