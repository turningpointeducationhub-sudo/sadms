import { EventEmitter } from 'node:events';
import type { Response } from 'express';
import { logger } from './logger';

/**
 * Server-Sent Events broadcaster.
 *
 * SSE rather than WebSockets: the traffic here is entirely server -> client
 * (order status moved, new order arrived, target achieved). SSE runs over
 * plain HTTP, reconnects automatically in the browser, needs no separate
 * server or handshake, and passes through proxies that block WebSocket
 * upgrades. Adding Socket.io would mean sticky sessions or Redis pub/sub for
 * no capability this system actually uses.
 *
 * To scale beyond one process, replace this emitter with Redis pub/sub —
 * every publisher already goes through publish(), so nothing else changes.
 */

export type SseEventType =
  | 'order.created'
  | 'order.status_changed'
  | 'order.cancelled'
  | 'notification.created'
  | 'target.achieved'
  | 'stock.low'
  | 'heartbeat';

export interface SseEvent {
  type: SseEventType;
  tenantId: string;
  /**
   * Audience, as a UNION with `roles`: a subscriber receives the event if
   * their id is listed here OR their role is listed there.
   *
   * If both are omitted the event goes to the whole tenant, which is almost
   * never what an order event wants — see the note on publish().
   */
  userIds?: string[];
  /** Roles that receive this event. Union with `userIds`, not intersection. */
  roles?: string[];
  payload: unknown;
}

interface Subscriber {
  id: string;
  tenantId: string;
  userId: string;
  role: string;
  res: Response;
}

const emitter = new EventEmitter();
// Each connected browser tab is a listener; the default cap of 10 is far too low.
emitter.setMaxListeners(0);

const subscribers = new Map<string, Subscriber>();

export function subscribe(subscriber: Subscriber): () => void {
  subscribers.set(subscriber.id, subscriber);
  logger.debug({ subscriberId: subscriber.id, total: subscribers.size }, 'SSE client connected');

  return () => {
    subscribers.delete(subscriber.id);
    logger.debug({ subscriberId: subscriber.id, total: subscribers.size }, 'SSE client disconnected');
  };
}

/**
 * Fan an event out to its audience.
 *
 * `userIds` and `roles` are a UNION, not an intersection. An order moving
 * status has to reach three different kinds of subscriber — the admins (a
 * role), the retailer whose order it is (a user), and the executive who owns
 * the shop (another user) — and no single AND-filter expresses that. Treating
 * them as an intersection would silently deliver to nobody.
 *
 * An event with neither field set goes to the entire tenant. That is correct
 * only for genuinely tenant-wide news; anything carrying a shop name, an order
 * number or a person's figures must name its audience, or one retailer will
 * watch another retailer's orders move in real time.
 */
export function publish(event: SseEvent): void {
  const frame = `event: ${event.type}\ndata: ${JSON.stringify(event.payload)}\n\n`;

  const targeted = Boolean(event.userIds?.length) || Boolean(event.roles?.length);

  for (const subscriber of subscribers.values()) {
    if (subscriber.tenantId !== event.tenantId) continue;

    if (targeted) {
      const byUser = event.userIds?.includes(subscriber.userId) ?? false;
      const byRole = event.roles?.includes(subscriber.role) ?? false;

      if (!byUser && !byRole) continue;
    }

    try {
      subscriber.res.write(frame);
    } catch (error) {
      // A dead socket must not take down the publish loop for everyone else.
      logger.warn({ err: error, subscriberId: subscriber.id }, 'SSE write failed; dropping subscriber');
      subscribers.delete(subscriber.id);
    }
  }
}

/**
 * Periodic comment frame. Proxies and load balancers close idle connections
 * after 30–60s; this keeps the stream alive without sending a real event.
 */
export function startHeartbeat(intervalMs = 25_000): NodeJS.Timeout {
  const timer = setInterval(() => {
    for (const subscriber of subscribers.values()) {
      try {
        subscriber.res.write(': heartbeat\n\n');
      } catch {
        subscribers.delete(subscriber.id);
      }
    }
  }, intervalMs);

  timer.unref();

  return timer;
}

export function subscriberCount(): number {
  return subscribers.size;
}
