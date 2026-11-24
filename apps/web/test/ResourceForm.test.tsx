import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { describe, expect, it, vi } from 'vitest';
import { ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';

/**
 * The shared edit form.
 *
 * Written to reproduce a live bug: opening a GST rate, changing nothing and
 * pressing Save silently flipped `isActive` from true to false, deactivating
 * every tax rate in the system. The audit trail showed the only change was
 * `isActive: [true, false]` — so the checkbox was rendering unchecked for a
 * record that was active.
 */
describe('ResourceForm', () => {
  const fields: FormFieldConfig[] = [
    { name: 'name', label: 'Name', required: true },
    { name: 'rate', label: 'GST rate %', type: 'number' },
    { name: 'isDefault', label: 'Use as the default rate', type: 'checkbox' },
    { name: 'isActive', label: 'Active', type: 'checkbox' },
  ];

  function setup(overrides: Partial<React.ComponentProps<typeof ResourceForm>> = {}) {
    const onSubmit = vi.fn();

    const result = render(
      <ResourceForm
        open
        onOpenChange={vi.fn()}
        title="Edit GST rate"
        fields={fields}
        onSubmit={onSubmit}
        {...overrides}
      />,
    );

    return { onSubmit, ...result };
  }

  it('checks a checkbox whose initial value is true', async () => {
    setup({ initialValues: { name: 'GST 18%', rate: 18, isDefault: false, isActive: true } });

    expect(await screen.findByLabelText('Active')).toBeChecked();
    expect(screen.getByLabelText('Use as the default rate')).not.toBeChecked();
  });

  it('REGRESSION: saving an untouched form preserves isActive', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setup({
      initialValues: { name: 'GST 18%', rate: 18, isDefault: false, isActive: true },
    });

    await user.click(await screen.findByRole('button', { name: /save/i }));

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());

    // The whole bug: this used to come back false and deactivate the record.
    expect(onSubmit.mock.calls[0]![0]).toMatchObject({
      name: 'GST 18%',
      isActive: true,
      isDefault: false,
    });
  });

  it('sends false when the user actually unticks the box', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setup({
      initialValues: { name: 'GST 18%', rate: 18, isDefault: false, isActive: true },
    });

    await user.click(await screen.findByLabelText('Active'));
    await user.click(screen.getByRole('button', { name: /save/i }));

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.calls[0]![0]).toMatchObject({ isActive: false });
  });

  it('re-syncs when a DIFFERENT record is opened without closing first', async () => {
    /*
     * The parent can swap `initialValues` while the dialog stays open — for
     * example clicking Edit on another row from a list rendered behind it.
     * Keying the reset on `open` alone leaves the previous record's values on
     * screen, so the user edits row A believing they are editing row B.
     */
    const { rerender } = setup({
      initialValues: { name: 'GST 18%', rate: 18, isDefault: false, isActive: true },
    });

    expect(await screen.findByLabelText('Active')).toBeChecked();

    rerender(
      <ResourceForm
        open
        onOpenChange={vi.fn()}
        title="Edit GST rate"
        fields={fields}
        onSubmit={vi.fn()}
        recordKey="rate-2"
        initialValues={{ name: 'Exempt', rate: 0, isDefault: false, isActive: false }}
      />,
    );

    await waitFor(() => expect(screen.getByLabelText('Active')).not.toBeChecked());
    expect(screen.getByLabelText(/^Name/)).toHaveValue('Exempt');
  });

  it('populates text and number inputs from initial values', async () => {
    setup({ initialValues: { name: 'GST 12%', rate: 12, isDefault: true, isActive: true } });

    // A required field's accessible name includes the "*" marker, so these
    // are matched loosely rather than as an exact string.
    expect(await screen.findByLabelText(/^Name/)).toHaveValue('GST 12%');
    expect(screen.getByLabelText(/^GST rate %/)).toHaveValue(12);
    expect(screen.getByLabelText('Use as the default rate')).toBeChecked();
  });

  it('defaults a checkbox to false when no initial value is supplied', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setup({ initialValues: { name: 'New rate' } });

    await user.click(await screen.findByRole('button', { name: /save/i }));

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.calls[0]![0]).toMatchObject({ isActive: false, isDefault: false });
  });

  it('shows server field errors against the right input', async () => {
    setup({
      initialValues: { name: '' },
      fieldErrors: { name: ['This name is already in use.'] },
    });

    expect(await screen.findByText('This name is already in use.')).toBeInTheDocument();
  });

  it('nests dotted field names into an object', async () => {
    const user = userEvent.setup();
    const onSubmit = vi.fn();

    render(
      <ResourceForm
        open
        onOpenChange={vi.fn()}
        title="New retailer"
        fields={[
          { name: 'shopName', label: 'Shop name', required: true },
          { name: 'address.city', label: 'City', required: true },
          { name: 'address.pincode', label: 'PIN code', required: true },
        ]}
        initialValues={{ shopName: 'Test Shop', 'address.city': 'Pune', 'address.pincode': '411001' }}
        onSubmit={onSubmit}
      />,
    );

    await user.click(await screen.findByRole('button', { name: /save/i }));

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.calls[0]![0]).toEqual({
      shopName: 'Test Shop',
      address: { city: 'Pune', pincode: '411001' },
    });
  });

  it('omits fields hidden by a visibility predicate', async () => {
    const user = userEvent.setup();
    const onSubmit = vi.fn();

    render(
      <ResourceForm
        open
        onOpenChange={vi.fn()}
        title="New retailer"
        fields={[
          { name: 'allowDirectOrdering', label: 'Enable portal', type: 'checkbox' },
          {
            name: 'portalPassword',
            label: 'Portal password',
            type: 'password',
            visible: (values) => Boolean(values.allowDirectOrdering),
          },
        ]}
        initialValues={{ allowDirectOrdering: false }}
        onSubmit={onSubmit}
      />,
    );

    expect(screen.queryByLabelText('Portal password')).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /save/i }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalled());

    expect(onSubmit.mock.calls[0]![0]).not.toHaveProperty('portalPassword');
  });
});

/**
 * F-2: exact-10-digit phone format, client-side.
 *
 * Mirrors SalesExecutivesPage.tsx's real phone field config exactly (same
 * validate function, same inputMode) — this is the generic mechanism the
 * page wires up, proven once here rather than through a full page render
 * that would need to mock useCrud/useOptions/useMyBeatToday/useAuth for no
 * additional coverage of the behavior actually in question.
 */
describe('ResourceForm — field-level format validation (F-2 phone digits)', () => {
  const phoneField: FormFieldConfig = {
    name: 'phone', label: 'Mobile number', type: 'tel', inputMode: 'numeric', required: true, maxLength: 10,
    validate: (value) =>
      typeof value === 'string' && !/^[0-9]{10}$/.test(value) ? 'Phone number must be exactly 10 digits.' : null,
  };

  function setupPhoneForm(initialPhone = '') {
    const onSubmit = vi.fn();
    const utils = render(
      <ResourceForm
        open
        onOpenChange={vi.fn()}
        title="New sales executive"
        fields={[{ name: 'name', label: 'Full name', required: true }, phoneField]}
        initialValues={{ name: 'Test Exec', phone: initialPhone }}
        onSubmit={onSubmit}
      />,
    );

    return { onSubmit, ...utils };
  }

  async function fillPhoneAndSubmit(phone: string) {
    const user = userEvent.setup();
    const result = setupPhoneForm();
    const input = await screen.findByLabelText(/mobile number/i);

    if (phone) await user.type(input, phone);
    await user.click(screen.getByRole('button', { name: /save/i }));

    return result;
  }

  it('sets inputMode="numeric" on the phone input for the mobile keyboard', async () => {
    setupPhoneForm();
    expect(await screen.findByLabelText(/mobile number/i)).toHaveAttribute('inputmode', 'numeric');
  });

  it('CREATE_10_DIGIT_TEST: a valid 10-digit phone submits', async () => {
    const { onSubmit } = await fillPhoneAndSubmit('9000000101');

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.calls[0]![0]).toMatchObject({ phone: '9000000101' });
  });

  it('CREATE_9_DIGIT_TEST: a 9-digit phone is rejected client-side, blocking submit', async () => {
    const { onSubmit } = await fillPhoneAndSubmit('900000011');

    expect(await screen.findByText('Phone number must be exactly 10 digits.')).toBeInTheDocument();
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('CREATE_11_DIGIT_TEST: an 11-digit phone is rejected client-side, blocking submit', async () => {
    const { onSubmit } = await fillPhoneAndSubmit('90000001010');

    expect(await screen.findByText('Phone number must be exactly 10 digits.')).toBeInTheDocument();
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('CREATE_NON_DIGIT_TEST: a non-digit value is rejected client-side, blocking submit', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setupPhoneForm();
    const input = await screen.findByLabelText(/mobile number/i);

    // maxLength=10 on the underlying <input> would otherwise truncate a
    // longer typed string before it reaches state — paste bypasses that,
    // which is exactly how a stray "+91" prefix or dash gets in for real.
    await user.click(input);
    await user.paste('abcdefghij');
    await user.click(screen.getByRole('button', { name: /save/i }));

    expect(await screen.findByText('Phone number must be exactly 10 digits.')).toBeInTheDocument();
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('does not silently transform a pasted +91-prefixed number — rejects it instead', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setupPhoneForm();
    const input = await screen.findByLabelText(/mobile number/i);

    await user.click(input);
    await user.paste('+919000000101');
    await user.click(screen.getByRole('button', { name: /save/i }));

    expect(await screen.findByText('Phone number must be exactly 10 digits.')).toBeInTheDocument();
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('EDIT_VALID_PHONE_TEST: an existing valid 10-digit phone loads and re-saves unchanged', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setupPhoneForm('9000000101');

    expect(await screen.findByLabelText(/mobile number/i)).toHaveValue('9000000101');
    await user.click(screen.getByRole('button', { name: /save/i }));

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.calls[0]![0]).toMatchObject({ phone: '9000000101' });
  });

  it('EDIT_INVALID_PHONE_TEST: an existing malformed phone (e.g. the old 9-digit data) blocks save until corrected', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setupPhoneForm('900000010');

    const input = await screen.findByLabelText(/mobile number/i);
    expect(input).toHaveValue('900000010');

    await user.click(screen.getByRole('button', { name: /save/i }));
    expect(await screen.findByText('Phone number must be exactly 10 digits.')).toBeInTheDocument();
    expect(onSubmit).not.toHaveBeenCalled();

    // Correcting it clears the error and allows a normal save — historical
    // data is never silently rewritten, only blocked until fixed by hand.
    await user.type(input, '1');
    await user.click(screen.getByRole('button', { name: /save/i }));

    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.calls[0]![0]).toMatchObject({ phone: '9000000101' });
  });

  it('clears the client-side error as soon as the field is edited, before the next submit', async () => {
    const user = userEvent.setup();
    setupPhoneForm();
    const input = await screen.findByLabelText(/mobile number/i);

    await user.type(input, '900000011');
    await user.click(screen.getByRole('button', { name: /save/i }));
    expect(await screen.findByText('Phone number must be exactly 10 digits.')).toBeInTheDocument();

    await user.type(input, '0');
    await waitFor(() =>
      expect(screen.queryByText('Phone number must be exactly 10 digits.')).not.toBeInTheDocument());
  });

  it('empty phone: no format error shown, follows existing required-field behavior (server owns that message)', async () => {
    const user = userEvent.setup();
    const { onSubmit } = setupPhoneForm('');

    await user.click(screen.getByRole('button', { name: /save/i }));

    expect(screen.queryByText('Phone number must be exactly 10 digits.')).not.toBeInTheDocument();
    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
  });
});
