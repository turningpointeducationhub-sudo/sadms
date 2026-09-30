/**
 * Driver Master (Vehicle Planning Phase 5A) — shared response shapes.
 *
 * Mirrored against DriverController.php's actual present() shape, not
 * guessed.
 */

export interface DriverUserInfo {
  id: string;
  email: string | null;
  status: string | null;
  lastLoginAt: string | null;
}

export interface DriverRow {
  id: string;
  code: string;
  name: string;
  phone: string;
  licenseNumber: string | null;
  notes: string | null;
  isActive: boolean;
  userId: string | null;
  user: DriverUserInfo | null;
  createdAt: string;
  updatedAt: string;
}

export interface DriverOption {
  id: string;
  code: string;
  name: string;
  phone: string;
  licenseNumber: string | null;
}
