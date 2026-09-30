/**
 * Godown / Dispatch Location Master — Vehicle Planning Phase 5E — shared
 * response shapes. Mirrored exactly against GodownController.php's actual
 * present()/options() output, not guessed.
 */

export interface GodownRow {
  id: string;
  code: string;
  name: string;
  address: string | null;
  latitude: number | null;
  longitude: number | null;
  isDefault: boolean;
  isActive: boolean;
  notes: string | null;
  createdAt: string;
  updatedAt: string;
}

/** The lightweight shape returned by GET /godowns/options, for the Vehicle Plan godown picker. */
export interface GodownOption {
  id: string;
  code: string;
  name: string;
  address: string | null;
  latitude: number | null;
  longitude: number | null;
  isDefault: boolean;
}
