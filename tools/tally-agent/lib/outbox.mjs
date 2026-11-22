// Answers from TallyPrime that could not be reported to SADMS yet (internet down for a moment). Kept in a small file
// and sent first on the next cycle, so SADMS learns what TallyPrime already did. (Even if one were lost, SADMS would
// re-send that voucher later and TallyPrime would update — not duplicate — it, because of its REMOTEID.)
import { mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import path from 'node:path';

export class Outbox {
  constructor(file) {
    this.file = file;
    this.items = [];
    try {
      const parsed = JSON.parse(readFileSync(file, 'utf8'));
      if (Array.isArray(parsed)) this.items = parsed;
    } catch {
      this.items = [];
    }
  }

  get size() {
    return this.items.length;
  }

  add(results) {
    this.items.push(...results);
    this.save();
  }

  take(max = 100) {
    return this.items.slice(0, max);
  }

  drop(count) {
    this.items.splice(0, count);
    this.save();
  }

  save() {
    mkdirSync(path.dirname(this.file), { recursive: true });
    const tmp = `${this.file}.tmp`;
    writeFileSync(tmp, JSON.stringify(this.items), 'utf8');
    renameSync(tmp, this.file);
  }
}
