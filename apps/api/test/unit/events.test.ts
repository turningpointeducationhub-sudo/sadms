import type { Response } from 'express';
import { describe, expect, it } from 'vitest';
import { publish, subscribe } from '../../src/lib/events';

/**
 * SSE fan-out.
 *
 * The REST layer scopes every order query by role and ownership. The live
 * channel is the way around all of that: an unaddressed publish reached every
 * open tab in the tenant, so one shop watched another shop's orders move in
 * real time. These tests pin who receives what.
 */
describe('SSE fan-out', () => {
  /** A subscriber that records the frames written to it. */
  function fake(id: string, tenantId: string, userId: string, role: string) {
    const frames: string[] = [];
    const res = { write: (chunk: string) => { frames.push(chunk); return true; } } as unknown as Response;

    const unsubscribe = subscribe({ id, tenantId, userId, role, res });

    return { frames, unsubscribe, saw: (text: string) => frames.some((f) => f.includes(text)) };
  }

  function scenario() {
    const tenant = 'tenant-a';

    const admin = fake('s-admin', tenant, 'user-admin', 'SUPER_ADMIN');
    const execA = fake('s-exec-a', tenant, 'user-exec-a', 'SALES_EXECUTIVE');
    const execB = fake('s-exec-b', tenant, 'user-exec-b', 'SALES_EXECUTIVE');
    const shopA = fake('s-shop-a', tenant, 'user-shop-a', 'RETAILER');
    const shopB = fake('s-shop-b', tenant, 'user-shop-b', 'RETAILER');
    const outsider = fake('s-other', 'tenant-b', 'user-outsider', 'SUPER_ADMIN');

    const all = [admin, execA, execB, shopA, shopB, outsider];
    const cleanup = () => all.forEach((subscriber) => subscriber.unsubscribe());

    return { tenant, admin, execA, execB, shopA, shopB, outsider, cleanup };
  }

  it('sends an order event only to the office and the two parties to it', () => {
    const s = scenario();

    try {
      publish({
        type: 'order.status_changed',
        tenantId: s.tenant,
        roles: ['SUPER_ADMIN'],
        userIds: ['user-shop-a', 'user-exec-a'],
        payload: { orderNumber: 'SO/2026-27/00001', retailer: 'Shop A' },
      });

      // The three who should see it.
      expect(s.admin.saw('SO/2026-27/00001')).toBe(true);
      expect(s.shopA.saw('SO/2026-27/00001')).toBe(true);
      expect(s.execA.saw('SO/2026-27/00001')).toBe(true);

      // The regression: these three used to receive it as well, learning a
      // competitor shop's name, order number and status.
      expect(s.shopB.frames).toHaveLength(0);
      expect(s.execB.frames).toHaveLength(0);
      expect(s.outsider.frames).toHaveLength(0);
    } finally {
      s.cleanup();
    }
  });

  it('treats userIds and roles as a union, not an intersection', () => {
    const s = scenario();

    try {
      publish({
        type: 'order.created',
        tenantId: s.tenant,
        roles: ['SUPER_ADMIN'],
        userIds: ['user-shop-a'],
        payload: { orderNumber: 'X' },
      });

      /*
       * The admin matches by role but not by id; the shop matches by id but
       * not by role. Under intersection semantics this event would reach
       * nobody at all — which is exactly why naming both had to change the
       * filter, not just the call sites.
       */
      expect(s.admin.saw('X')).toBe(true);
      expect(s.shopA.saw('X')).toBe(true);
      expect(s.shopB.frames).toHaveLength(0);
    } finally {
      s.cleanup();
    }
  });

  it('never crosses a tenant boundary even for an unaddressed event', () => {
    const s = scenario();

    try {
      publish({ type: 'heartbeat', tenantId: s.tenant, payload: { tick: 1 } });

      expect(s.admin.saw('tick')).toBe(true);
      expect(s.shopA.saw('tick')).toBe(true);
      expect(s.outsider.frames).toHaveLength(0);
    } finally {
      s.cleanup();
    }
  });

  it('delivers to nobody when the named audience is not connected', () => {
    const s = scenario();

    try {
      publish({
        type: 'order.status_changed',
        tenantId: s.tenant,
        roles: [],
        userIds: ['user-nobody'],
        payload: { orderNumber: 'Y' },
      });

      expect([s.admin, s.execA, s.shopA, s.shopB].every((sub) => sub.frames.length === 0)).toBe(true);
    } finally {
      s.cleanup();
    }
  });
});
