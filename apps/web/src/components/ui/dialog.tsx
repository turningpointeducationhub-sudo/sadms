import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import * as React from 'react';
import { translate } from '@/i18n';
import { cn } from '@/lib/utils';

/**
 * Modal dialog built on Radix.
 *
 * Radix rather than a hand-rolled div: it handles focus trapping, restoring
 * focus to the trigger on close, Escape, scroll locking and the ARIA wiring.
 * Every one of those is easy to omit and each omission makes the app unusable
 * with a keyboard or a screen reader.
 */

/**
 * P30 — opt-in for DialogContent's className: centre on the phone's screen (vw/vh) rather than on the layout viewport (%).
 * When something on the page is wider than the phone (e.g. the header with enlarged text), mobile browsers widen the layout
 * viewport and a 50 %-centred dialog lands partly off-screen with its buttons out of reach. vw/vh stay the screen's size;
 * on a page that fits the screen both give the same position. Used by the New retailer form.
 */
export const DIALOG_SCREEN_CENTRED = 'left-[50vw] top-[calc(50vh_+_var(--toast-reserve,0px)_/_2)]';

export const Dialog = DialogPrimitive.Root;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogClose = DialogPrimitive.Close;

export const DialogContent = React.forwardRef<
  React.ElementRef<typeof DialogPrimitive.Content>,
  React.ComponentPropsWithoutRef<typeof DialogPrimitive.Content> & { size?: 'sm' | 'md' | 'lg' | 'xl' }
>(({ className, children, size = 'md', ...props }, ref) => (
  <DialogPrimitive.Portal>
    <DialogPrimitive.Overlay
      className="fixed inset-0 z-50 bg-black/50 data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0"
    />
    <DialogPrimitive.Content
      ref={ref}
      className={cn(
        // --toast-reserve (ToastDock) is the band notifications occupy at the top; centre the dialog in what is left.
        'fixed left-1/2 top-[calc(50%_+_var(--toast-reserve,0px)_/_2)] z-50 flex max-h-[calc(92vh_-_var(--toast-reserve,0px))] w-[calc(100vw-2rem)] -translate-x-1/2 -translate-y-1/2',
        'flex-col rounded-lg border border-border bg-card shadow-xl duration-200',
        'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
        { sm: 'max-w-md', md: 'max-w-2xl', lg: 'max-w-4xl', xl: 'max-w-6xl' }[size],
        className,
      )}
      {...props}
    >
      {children}
      <DialogPrimitive.Close
        className="absolute right-3 top-3 rounded-sm p-1 text-muted-foreground opacity-70 transition-opacity hover:opacity-100 focus:outline-none focus:ring-2 focus:ring-ring"
        aria-label={translate('common.close')}
      >
        <X className="size-4" />
      </DialogPrimitive.Close>
    </DialogPrimitive.Content>
  </DialogPrimitive.Portal>
));
DialogContent.displayName = 'DialogContent';

export const DialogHeader = ({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) => (
  <div className={cn('shrink-0 border-b border-border px-5 py-4 pr-12', className)} {...props} />
);

export const DialogTitle = React.forwardRef<
  React.ElementRef<typeof DialogPrimitive.Title>,
  React.ComponentPropsWithoutRef<typeof DialogPrimitive.Title>
>(({ className, ...props }, ref) => (
  <DialogPrimitive.Title
    ref={ref}
    className={cn('text-base font-semibold leading-none tracking-tight', className)}
    {...props}
  />
));
DialogTitle.displayName = 'DialogTitle';

export const DialogDescription = React.forwardRef<
  React.ElementRef<typeof DialogPrimitive.Description>,
  React.ComponentPropsWithoutRef<typeof DialogPrimitive.Description>
>(({ className, ...props }, ref) => (
  <DialogPrimitive.Description
    ref={ref}
    className={cn('mt-1 text-sm text-muted-foreground', className)}
    {...props}
  />
));
DialogDescription.displayName = 'DialogDescription';

/** Scrolls independently so long forms keep their header and footer visible. */
export const DialogBody = ({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) => (
  <div className={cn('scrollbar-thin min-h-0 flex-1 overflow-y-auto px-5 py-4', className)} {...props} />
);

export const DialogFooter = ({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) => (
  <div
    className={cn(
      'flex shrink-0 flex-wrap items-center justify-end gap-2 border-t border-border bg-muted/40 px-5 py-3',
      className,
    )}
    {...props}
  />
);
