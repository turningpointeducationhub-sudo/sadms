import { useQuery } from '@tanstack/react-query';
import { ArrowLeft, History, Home, LifeBuoy, RotateCcw, Send, X } from 'lucide-react';
import * as React from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Badge, Button, Spinner } from '@/components/ui';
import { apiGet, apiPatch, apiPost, parseApiError } from '@/lib/api';
import { type AssistantLang, LANG_LABELS, T, istTime, routeLabel } from '@/lib/assistantI18n';
import { useT } from '@/i18n';
import { cn } from '@/lib/utils';

/**
 * P22 — SADMS Help Assistant: guided help with live SADMS information (no AI) for Admin, Sales Executive and Driver.
 *
 * Button-first: role quick actions, record pickers and follow-up buttons; typed text is a convenience matched on the
 * server by reviewed rules. Every answer that read live data says so ("Guided help • Live SADMS data" + check time);
 * fixed help text is labelled "Guided help" only. The assistant never changes anything — buttons only open screens.
 *
 * Layout rules (P20):
 *   - Non-modal, mounted once in AppShell: the page underneath (and any half-filled form) stays mounted.
 *   - Desktop (lg+): side panel under the header; AppShell pads the page so no page button is hidden.
 *   - Phones: sheet from below the notification band (--toast-reserve) to just above the mobile Home bar.
 *   - `embedded`: inside the driver's Delivered sheet, as a layer over it — the sheet (and its entries) stays mounted.
 *
 * Only the route (and, on the driver delivery screen, the order id) is sent as context — never form contents.
 */

export const ASSISTANT_ROLES = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'] as const;

interface ActionRef { intent: string; params: Record<string, string> | [] }
interface Option { label: string; action: ActionRef }
interface Source { kind: string; label: string; checkedAt: string }
interface Nav { route: string; label: string }
interface Expect { intent: string; param: string }

interface Bootstrap {
  enabled: boolean;
  language: AssistantLang | null;
  menu: Option[];
  menuLanguage: AssistantLang;
  maxInputChars: number;
}

interface Msg {
  id: string | null;
  role: 'user' | 'assistant';
  text: string;
  options?: Option[];
  expect?: Expect | null;
  live?: boolean;
  failed?: boolean;
  redacted?: boolean;
  sources?: Source[];
  topics?: { id: string; title: string }[];
  actions?: Nav[];
  context?: string | null;
  checkedAt?: string | null;
  createdAt?: string;
  local?: 'error';
  retry?: Step;
}

interface AskResponse { conversationId: string | null; language: AssistantLang; message: Msg }
interface ConversationSummary { id: string; title: string; updatedAt: string }

/** One user step: a button action or typed text. Kept in a stack for Back. */
type Step = { action: ActionRef; label: string } | { message: string };

/** Header entry. `desktopOnly` (Admin/SE): below lg their entry is the bottom-bar half instead (header full at 360 px). */
export function AskSadmsButton({ onClick, open, desktopOnly }: { onClick: () => void; open: boolean; desktopOnly?: boolean }) {
  const t = useT();

  return (
    <Button
      variant={open ? 'secondary' : 'ghost'}
      size="sm"
      className={cn('h-9 gap-1.5 px-2 sm:px-3', desktopOnly && 'hidden lg:inline-flex')}
      onClick={onClick}
      aria-label={t('help.assistant')}
      aria-expanded={open}
      data-testid="ask-sadms-open"
    >
      <LifeBuoy className="size-5" />
      <span className="hidden sm:inline">{t('help.label')}</span>
    </Button>
  );
}

/** Admin/SE phones and tablets: the right half of the persistent bottom bar. */
export function AskSadmsBarButton({ onClick, open }: { onClick: () => void; open: boolean }) {
  const t = useT();

  return (
    <button
      type="button"
      onClick={onClick}
      aria-expanded={open}
      aria-label={t('help.assistant')}
      className={cn('flex h-14 flex-1 items-center justify-center gap-2 text-sm font-medium transition-colors active:bg-accent',
        open ? 'text-primary' : 'text-muted-foreground hover:text-foreground')}
      data-testid="ask-sadms-open-bar"
    >
      <LifeBuoy className="size-5 shrink-0" />
      {t('help.label')}
    </button>
  );
}

function useIsDesktop(): boolean {
  const query = '(min-width: 1024px)';
  const [match, setMatch] = React.useState(() => typeof window !== 'undefined' && window.matchMedia(query).matches);
  React.useEffect(() => {
    const mq = window.matchMedia(query);
    const on = () => setMatch(mq.matches);
    mq.addEventListener('change', on);
    return () => mq.removeEventListener('change', on);
  }, []);
  return match;
}

/** Height hidden by the phone keyboard (0 when closed or on desktop). */
function useKeyboardInset(active: boolean): number {
  const [inset, setInset] = React.useState(0);
  React.useEffect(() => {
    const vv = window.visualViewport;
    if (!active || !vv) return undefined;
    const update = () => setInset(Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop)));
    update();
    vv.addEventListener('resize', update);
    vv.addEventListener('scroll', update);
    return () => {
      vv.removeEventListener('resize', update);
      vv.removeEventListener('scroll', update);
    };
  }, [active]);
  return inset;
}

export function AskSadmsPanel({
  open,
  onClose,
  hasMobileHomeBar = false,
  embedded,
}: {
  open: boolean;
  onClose: () => void;
  hasMobileHomeBar?: boolean;
  /** Inside the driver's Delivered sheet: the trip route + the order being delivered. */
  embedded?: { route: string; orderId: string };
}) {
  const location = useLocation();
  const navigate = useNavigate();
  const route = embedded?.route ?? location.pathname;

  // Chosen (saved) language — or, until one is chosen, the language the server detected from the last question.
  const [chosen, setChosen] = React.useState<AssistantLang | null>(null);
  const [detected, setDetected] = React.useState<AssistantLang>('en');
  const saved = useQuery({ queryKey: ['assistant-bootstrap', 'saved'], queryFn: () => apiGet<Bootstrap>('/assistant/bootstrap'), enabled: open, staleTime: 5 * 60_000 });
  React.useEffect(() => {
    if (saved.data?.language && chosen === null) setChosen(saved.data.language);
  }, [saved.data?.language, chosen]);
  const lang: AssistantLang = chosen ?? detected;
  const t = T[lang];
  // Quick-action labels come from the server in the current language.
  const boot = useQuery({
    queryKey: ['assistant-bootstrap', lang],
    queryFn: () => apiGet<Bootstrap>('/assistant/bootstrap', { lang }),
    enabled: open,
    staleTime: 5 * 60_000,
  });

  const [view, setView] = React.useState<'chat' | 'recent'>('chat');
  const [conversationId, setConversationId] = React.useState<string | null>(null);
  const [messages, setMessages] = React.useState<Msg[]>([]);
  const [steps, setSteps] = React.useState<Step[]>([]);
  const [draft, setDraft] = React.useState('');
  const [busy, setBusy] = React.useState(false);
  const [inputError, setInputError] = React.useState<string | null>(null);
  const [confirmedContext, setConfirmedContext] = React.useState<{ key: string; label: string } | null>(null);
  const listRef = React.useRef<HTMLDivElement>(null);
  const inputRef = React.useRef<HTMLTextAreaElement>(null);
  const isDesktop = useIsDesktop();
  const keyboard = useKeyboardInset(open && !isDesktop && !embedded);

  const recent = useQuery({
    queryKey: ['assistant-conversations'],
    queryFn: () => apiGet<ConversationSummary[]>('/assistant/conversations'),
    enabled: open && view === 'recent',
  });

  React.useEffect(() => {
    const el = listRef.current;
    if (el) el.scrollTop = el.scrollHeight; // plain property: older Android WebViews lack element.scrollTo
  }, [messages, busy]);

  React.useEffect(() => {
    if (open && isDesktop && !embedded) inputRef.current?.focus({ preventScroll: true });
  }, [open, isDesktop, embedded]);

  const lastExpect = [...messages].reverse().find((m) => m.role === 'assistant')?.expect ?? null;
  const contextKey = `${route}|${embedded?.orderId ?? ''}`;

  const changeLanguage = (l: AssistantLang) => {
    setChosen(l); // the conversation stays; new answers, buttons and controls switch language
    apiPatch('/assistant/preferences', { language: l }).catch(() => undefined);
  };

  const run = async (step: Step, { record = true }: { record?: boolean } = {}) => {
    if (busy) return;
    if ('message' in step) {
      const max = boot.data?.maxInputChars ?? 300;
      if (step.message.length > max) {
        setInputError(t.tooLong(max));
        return;
      }
      setInputError(null);
      setDraft('');
    }
    setMessages((m) => [...m, { id: null, role: 'user', text: 'message' in step ? step.message : step.label }]);
    if (record) setSteps((s) => [...s, step]);
    setBusy(true);
    try {
      const res = await apiPost<AskResponse>('/assistant/ask', {
        conversationId,
        language: 'action' in step ? lang : chosen,
        context: { route, ...(embedded ? { orderId: embedded.orderId } : {}) },
        ...('action' in step ? { action: step.action, label: step.label } : { message: step.message, expect: lastExpect }),
      });
      if (res.conversationId) setConversationId(res.conversationId);
      if (!chosen) setDetected(res.language);
      if (res.message.context) setConfirmedContext({ key: contextKey, label: res.message.context });
      setMessages((m) => [...m, { ...res.message, retry: res.message.failed ? step : undefined }]);
    } catch (error) {
      const { message: err } = parseApiError(error);
      setMessages((m) => [...m, { id: null, role: 'assistant', text: `${T[lang].failed} ${err}`, failed: true, local: 'error', retry: step }]);
    } finally {
      setBusy(false);
    }
  };

  const choose = (o: Option) => void run({ action: o.action, label: o.label });
  const mainMenu = () => void run({ action: { intent: 'menu', params: {} }, label: t.mainMenu });
  const startAgain = () => {
    setConversationId(null);
    setMessages([]);
    setSteps([]);
    setConfirmedContext(null);
    setView('chat');
  };
  /** Back: repeat the previous step (fetched again, so it is current and re-permissioned). */
  const back = () => {
    if (view === 'recent') {
      setView('chat');
      return;
    }
    const prev = steps[steps.length - 2];
    setSteps((s) => s.slice(0, -1));
    if (prev) void run(prev, { record: false });
    else startAgain();
  };

  const openConversation = async (id: string) => {
    try {
      const c = await apiGet<{ id: string; messages: Msg[] }>(`/assistant/conversations/${id}`);
      setConversationId(c.id);
      setMessages(c.messages);
      setSteps([]);
      setView('chat');
    } catch {
      setView('chat');
    }
  };

  const go = (target: string) => {
    navigate(target);
    if (!isDesktop || embedded) onClose();
  };

  if (!open) return null;

  const ctxLabel = confirmedContext?.key === contextKey ? confirmedContext.label : routeLabel(route, lang);
  const off = boot.data?.enabled === false;

  return (
    <section
      role="complementary"
      aria-label="SADMS Help Assistant"
      data-testid="ask-sadms-panel"
      className={cn(
        'flex flex-col bg-card',
        embedded
          ? 'absolute inset-0 z-20'
          : cn('fixed z-[45] border-border shadow-xl left-0 right-0 top-[var(--toast-reserve,0px)]',
            'lg:left-auto lg:top-[calc(3.5rem_+_var(--toast-reserve,0px))] lg:w-[400px] lg:border-l'),
      )}
      style={embedded ? undefined : {
        bottom: isDesktop ? 0 : keyboard > 0 ? keyboard : hasMobileHomeBar ? 'calc(3.5rem + 1px + env(safe-area-inset-bottom))' : 0, // bar is h-14 + 1px border
      }}
    >
      {/* Header: Back · title · Recent · Close */}
      <div className="flex shrink-0 items-center gap-1 border-b border-border px-2 py-2">
        <Button variant="ghost" size="icon" className="size-11" onClick={back} disabled={busy || (view === 'chat' && steps.length === 0)} aria-label={t.back} title={t.back} data-testid="ask-back">
          <ArrowLeft className="size-5" />
        </Button>
        <p className="min-w-0 flex-1 truncate text-sm font-semibold">{view === 'recent' ? t.recent : t.title}</p>
        {!embedded && (
          <Button variant="ghost" size="icon" className="size-11" onClick={() => setView('recent')} aria-label={t.recent} title={t.recent} data-testid="ask-recent">
            <History className="size-5" />
          </Button>
        )}
        <Button variant="ghost" size="icon" className="size-11" onClick={onClose} aria-label={t.close} title={t.close} data-testid="ask-close">
          <X className="size-5" />
        </Button>
      </div>

      {/* Language selector + context chip */}
      <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-border px-3 py-2">
        <div role="radiogroup" aria-label={t.language} className="inline-flex rounded-md border border-border p-0.5" data-testid="ask-lang">
          {(Object.keys(LANG_LABELS) as AssistantLang[]).map((l) => (
            <button
              key={l}
              type="button"
              role="radio"
              aria-checked={lang === l}
              onClick={() => changeLanguage(l)}
              className={cn('min-h-9 rounded px-2.5 text-sm transition-colors', lang === l ? 'bg-primary text-primary-foreground' : 'hover:bg-accent')}
              data-testid={`ask-lang-${l}`}
            >
              {LANG_LABELS[l]}
            </button>
          ))}
        </div>
        <span className="min-w-0 max-w-full rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground" data-testid="ask-context">
          {t.context}: {ctxLabel ?? t.noContext}
        </span>
      </div>

      {view === 'recent' ? (
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain p-2">
          {recent.isLoading && <div className="p-4"><Spinner /></div>}
          {recent.data?.length === 0 && <p className="p-4 text-sm text-muted-foreground">{t.noRecent}</p>}
          {recent.data?.map((c) => (
            <button key={c.id} type="button" onClick={() => void openConversation(c.id)} className="block w-full rounded-md px-3 py-2.5 text-left text-sm hover:bg-accent">
              <span className="block break-words">{c.title}</span>
              <span className="block text-xs text-muted-foreground">{istTime(c.updatedAt)}</span>
            </button>
          ))}
        </div>
      ) : (
        <div ref={listRef} className="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain px-3 py-3" aria-live="polite" data-testid="ask-messages">
          {off && <p className="rounded-md bg-muted p-3 text-sm">{t.off}</p>}
          {messages.length === 0 && !off && (
            <div className="space-y-2">
              <p className="text-xs text-muted-foreground">{t.intro}</p>
              {boot.isLoading && <Spinner />}
              {(boot.data?.menu ?? []).map((o) => (
                <button
                  key={`${o.action.intent}-${o.label}`}
                  type="button"
                  disabled={busy}
                  onClick={() => choose(o)}
                  className="block min-h-11 w-full rounded-md border border-border px-3 py-2.5 text-left text-sm hover:bg-accent"
                  data-testid={`ask-quick-${o.action.intent}`}
                >
                  {o.label}
                </button>
              ))}
            </div>
          )}
          {messages.map((m, i) => (
            <MessageBubble key={m.id ?? `local-${i}`} m={m} lang={lang} onAction={go} onChoose={choose} onRetry={(s) => void run(s, { record: false })} busy={busy} />
          ))}
          {busy && (
            <div className="flex items-center gap-2 text-sm text-muted-foreground" data-testid="ask-loading">
              <Spinner className="size-4" /> {t.checking}
            </div>
          )}
        </div>
      )}

      {view === 'chat' && !off && (
        <div
          className="shrink-0 border-t border-border p-2"
          style={{ paddingBottom: keyboard > 0 || embedded ? undefined : 'max(0.5rem, env(safe-area-inset-bottom))' }}
        >
          <div className="mb-2 flex gap-2">
            <Button variant="outline" size="sm" className="min-h-10 flex-1 gap-1.5" disabled={busy} onClick={mainMenu} data-testid="ask-main-menu">
              <Home className="size-4" /> {t.mainMenu}
            </Button>
            <Button variant="outline" size="sm" className="min-h-10 flex-1 gap-1.5" disabled={busy} onClick={startAgain} data-testid="ask-start-again">
              <RotateCcw className="size-4" /> {t.startAgain}
            </Button>
          </div>
          <form onSubmit={(e) => { e.preventDefault(); if (draft.trim()) void run({ message: draft.trim() }); }}>
            {inputError && <p role="alert" className="px-1 pb-1 text-xs text-destructive">{inputError}</p>}
            <div className="flex items-end gap-2">
              <textarea
                ref={inputRef}
                value={draft}
                onChange={(e) => setDraft(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); if (draft.trim()) void run({ message: draft.trim() }); }
                }}
                rows={1}
                maxLength={(boot.data?.maxInputChars ?? 300) + 50}
                placeholder={t.placeholder}
                aria-label={t.placeholder}
                // 16px text keeps iOS from zooming the page when the box gets focus.
                className="max-h-32 min-h-11 flex-1 resize-none rounded-md border border-input bg-background px-3 py-2.5 text-base focus:outline-none focus:ring-2 focus:ring-ring"
                data-testid="ask-input"
              />
              <Button type="submit" size="icon" className="size-11 shrink-0" disabled={busy || !draft.trim()} aria-label={t.send} data-testid="ask-send">
                <Send className="size-5" />
              </Button>
            </div>
          </form>
        </div>
      )}
    </section>
  );
}

function MessageBubble({ m, lang, onAction, onChoose, onRetry, busy }: {
  m: Msg; lang: AssistantLang; onAction: (r: string) => void; onChoose: (o: Option) => void; onRetry: (s: Step) => void; busy: boolean;
}) {
  const t = T[lang];
  if (m.role === 'user') {
    return <div className="ml-auto max-w-[85%] whitespace-pre-line break-words rounded-lg bg-primary px-3 py-2 text-sm text-primary-foreground">{m.text}</div>;
  }
  return (
    <div className={cn('max-w-full space-y-2 rounded-lg border px-3 py-2 text-sm', m.failed ? 'border-destructive/40 bg-destructive/5' : 'border-border bg-muted/40')} data-testid="ask-answer">
      {!m.local && !m.redacted && (
        <Badge tone={m.live ? 'info' : 'neutral'} className="whitespace-normal" data-testid={m.live ? 'ask-badge-live' : 'ask-badge-static'}>
          {m.live ? t.liveBadge : t.staticBadge}
        </Badge>
      )}
      {/* Full text always: amounts and instructions are never cut to fit the layout. */}
      <p className="whitespace-pre-line break-words leading-relaxed">{m.text}</p>
      {(m.options?.length ?? 0) > 0 && (
        <div className="space-y-1.5">
          {m.options!.map((o, i) => (
            <Button key={`${o.label}-${i}`} variant="outline" size="sm" className="h-auto min-h-10 w-full justify-start whitespace-normal py-2 text-left" disabled={busy} onClick={() => onChoose(o)} data-testid="ask-option">
              {o.label}
            </Button>
          ))}
        </div>
      )}
      {(m.actions?.length ?? 0) > 0 && (
        <div className="flex flex-wrap gap-2">
          {m.actions!.slice(0, 2).map((a) => (
            <Button key={a.route} size="sm" className="h-auto min-h-10 whitespace-normal" onClick={() => onAction(a.route)} data-testid="ask-action">{t.openScreen(a.label)}</Button>
          ))}
        </div>
      )}
      {m.live && (m.sources?.length ?? 0) > 0 && (
        <p className="text-[11px] leading-snug text-muted-foreground" data-testid="ask-sources">
          {t.checked}: {m.sources!.map((s) => s.label).join(' · ')} — {istTime(m.sources![0].checkedAt)}
        </p>
      )}
      {(m.topics?.length ?? 0) > 0 && (
        <p className="text-[11px] leading-snug text-muted-foreground" data-testid="ask-topics">
          {t.topic}: {m.topics!.map((x) => x.title).join(' · ')}
        </p>
      )}
      {m.retry && (
        <Button variant="outline" size="sm" className="min-h-10 gap-1.5" disabled={busy} onClick={() => onRetry(m.retry!)} data-testid="ask-retry">
          <RotateCcw className="size-4" /> {t.retry}
        </Button>
      )}
    </div>
  );
}
