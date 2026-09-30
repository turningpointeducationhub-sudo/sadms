import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { StatCard } from '@/components/ui';

/**
 * Typography contract.
 *
 * Inter was named in the Tailwind stack and in `font-feature-settings` from
 * the first commit but never actually loaded — no @font-face, no import — so
 * every screen rendered in the OS system font and the Inter-specific character
 * variants did nothing. When the webfont was finally added it still did not
 * apply, because @fontsource registers the family as "Inter Variable" while
 * the stack asked for "Inter".
 *
 * Both mistakes are silent: the UI looks fine, just not as designed. These
 * tests assert the wiring that a screenshot would not catch.
 */
describe('typography wiring', () => {
  it('asks for the family name the bundled webfont actually registers', async () => {
    const config = await import('../tailwind.config.js');
    const stack = (config.default as { theme: { extend: { fontFamily: { sans: string[] } } } })
      .theme.extend.fontFamily.sans;

    // "Inter Variable" is what @fontsource-variable/inter declares. Asking for
    // plain "Inter" downloads the font and then ignores it.
    expect(stack[0]).toBe('Inter Variable');

    // A local static install should still be honoured before falling back.
    expect(stack).toContain('Inter');
    expect(stack[stack.length - 1]).toBe('sans-serif');
  });

  it('imports the webfont so it is bundled rather than fetched from a CDN', async () => {
    const fs = await import('node:fs/promises');
    const path = await import('node:path');
    // process.cwd() is the app root under vitest; import.meta.url is not a
    // file: URL in the jsdom environment.
    const main = await fs.readFile(path.resolve(process.cwd(), 'src/main.tsx'), 'utf8');

    expect(main).toMatch(/@fontsource-variable\/inter/);
    // A CDN link would break behind a corporate proxy and add a third-party
    // request to every page load.
    expect(main).not.toMatch(/fonts\.googleapis\.com/);
  });

  it('declares the Inter character variants that disambiguate codes', async () => {
    const fs = await import('node:fs/promises');
    const path = await import('node:path');
    const css = await fs.readFile(path.resolve(process.cwd(), 'src/index.css'), 'utf8');

    // cv02 separates 'l' from '1' and 'I' — the difference between reading a
    // SKU correctly and not.
    expect(css).toMatch(/cv02/);
    // Slashed zero on figures, for invoice numbers read aloud.
    expect(css).toMatch(/'zero'/);
    expect(css).toMatch(/font-optical-sizing/);
  });

  it('gives every headline figure the tabular metric treatment', () => {
    render(<StatCard label="Monthly sale" value="₹71,855" />);

    const figure = screen.getByText('₹71,855');

    // Tabular figures stop a currency column jittering as values change.
    expect(figure.className).toContain('metric');
  });

  it('renders the label in the shared eyebrow style', () => {
    render(<StatCard label="Monthly sale" value="₹71,855" />);

    expect(screen.getByText('Monthly sale').className).toContain('eyebrow');
  });
});
