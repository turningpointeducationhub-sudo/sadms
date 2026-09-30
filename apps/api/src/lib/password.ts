import bcrypt from 'bcryptjs';
import { env } from '../config/env';

/**
 * Password hashing and strength rules.
 *
 * bcrypt at cost 12 is roughly 250ms on typical server hardware — slow enough
 * to make offline cracking expensive, fast enough that a login does not feel
 * broken.
 */

export async function hashPassword(plain: string): Promise<string> {
  return bcrypt.hash(plain, env.BCRYPT_ROUNDS);
}

export async function verifyPassword(plain: string, hash: string): Promise<boolean> {
  return bcrypt.compare(plain, hash);
}

export function needsRehash(hash: string): boolean {
  try {
    return bcrypt.getRounds(hash) < env.BCRYPT_ROUNDS;
  } catch {
    return true;
  }
}

/**
 * A precomputed hash compared against when the account does not exist.
 *
 * Without it, "no such user" returns in ~1ms while "wrong password" takes
 * ~250ms, and that gap alone lets an attacker enumerate every valid email
 * address in the system.
 */
let dummyHashPromise: Promise<string> | null = null;

export function dummyHash(): Promise<string> {
  dummyHashPromise ??= bcrypt.hash('not-a-real-password-placeholder', env.BCRYPT_ROUNDS);

  return dummyHashPromise;
}

const COMMON_PASSWORDS = new Set([
  'password', 'password1', 'password123', '12345678', '123456789', 'qwerty123',
  'admin123', 'welcome1', 'letmein1', 'iloveyou', 'abc12345', 'admin@123',
  'password@1', 'india@123', 'welcome@123',
]);

export interface PasswordCheck {
  valid: boolean;
  errors: string[];
}

/**
 * Length is weighted most heavily because it contributes far more entropy
 * than character-class rules, which mostly push users toward "Password1!".
 */
export function checkPasswordStrength(password: string, personalInfo: string[] = []): PasswordCheck {
  const errors: string[] = [];

  if (password.length < 10) {
    errors.push('Password must be at least 10 characters long.');
  }
  if (password.length > 128) {
    errors.push('Password must be no more than 128 characters.');
  }
  if (!/[a-zA-Z]/.test(password)) {
    errors.push('Password must contain at least one letter.');
  }
  if (!/[0-9]/.test(password)) {
    errors.push('Password must contain at least one number.');
  }
  if (COMMON_PASSWORDS.has(password.toLowerCase())) {
    errors.push('That password is too common. Please choose something less predictable.');
  }

  const lowered = password.toLowerCase();
  for (const info of personalInfo) {
    const token = info?.trim().toLowerCase();
    if (token && token.length >= 4 && lowered.includes(token)) {
      errors.push('Password must not contain your name, email or phone number.');
      break;
    }
  }

  return { valid: errors.length === 0, errors };
}
