# Prompt: Ishibha demo website (paste into Claude Code, run in an empty folder)

Before you start: create the folder, put the logo at `public/brand/logo.png` (and any real product photos in `public/products/`), then run Claude Code in that folder and paste everything below the line.

---

You are a senior creative front-end engineer and e-commerce developer. Build a complete, polished **demo website** for **Ishibha** (ishibha.com), a boutique Indian women's fashion label (Instagram: @ishibha.co). The demo is for a client presentation, so it must look premium, run smoothly locally, and feel like a real store. Work autonomously: plan first, then build, run it, test it in a browser, and fix issues before you tell me it is done.

## 1. Brand and design direction
- Brand: Ishibha, a boutique ethnic and contemporary womenswear label. Tone: elegant, feminine, modern-traditional, luxurious but warm.
- Use the logo at `public/brand/logo.png` in the header, footer, loader and favicon. Derive the colour palette from the logo (if unsure: warm ivory #FAF6F0, deep maroon or wine, muted gold accent, charcoal text).
- Typography: a high-contrast serif for headings (Cormorant Garamond or Playfair Display) plus a clean sans for body (Inter or DM Sans), via `next/font`.
- Design inspiration (layout, rhythm, motion and merchandising ideas only, do NOT copy their text, images or branding): amukti.in, in.kalkifashion.com, azafashions.com. Take: big editorial hero, generous white space, category tiles, mega-menu navigation, sticky filter sidebar, quick-view and wishlist on product cards, size guide, "complete the look".
- Images: use my photos in `public/products/` if present. Otherwise generate tasteful placeholders (gradient or fabric-texture tiles with the product name). Never hotlink or scrape images from other sites.

## 2. Tech stack
- Next.js (App Router) + TypeScript + Tailwind CSS
- 3D: three.js via `@react-three/fiber` and `@react-three/drei`
- Scroll and motion: GSAP + ScrollTrigger, Lenis smooth scroll, Framer Motion for UI transitions
- State: Zustand (cart, wishlist, filters), persisted to localStorage
- Data: a local `data/products.ts` file with 24 realistic demo products (sarees, lehengas, kurta sets, co-ords, dupattas, jewellery). Each has id, slug, name, price, compare-at price, category, subcategory, fabric, colour, occasion, sizes, stock, rating, images, description, care instructions, tags.
- Keep it all runnable with `npm install && npm run dev`, with no external database needed for the demo.

## 3. The 3D, scroll-driven experience (the wow factor)
Make this feel like a 3D experience on scroll, but keep it tasteful and fast.
1. **Loader**: logo reveal with a thin gold progress line.
2. **Home hero**: a full-screen R3F canvas with a softly flowing 3D fabric or silk cloth (custom vertex shader waves, subtle mouse-reactive movement) in brand colours, with the headline and CTA overlaid. On scroll, the camera glides and the cloth morphs or unfolds into the next section.
3. **Scroll storytelling**: pinned sections using ScrollTrigger where 3D objects (floating fabric swatches, a rotating gold ornament or jhumka, a dupatta ribbon) move with scroll progress and text reveals line by line.
4. **Collections**: horizontal pinned scroll of collection cards with 3D tilt and parallax depth on hover.
5. **Product page**: a 3D "spin" viewer (drag to rotate) using a layered image 360 viewer or a simple 3D card flip, plus zoom on hover.
6. Smooth page transitions, magnetic buttons, custom cursor (desktop only), and image reveal animations.
7. **Performance and accessibility**: lazy-load the canvas, cap DPR at 1.5–2, pause rendering when off-screen, provide a static fallback for low-power or mobile devices and for `prefers-reduced-motion`, and aim for Lighthouse performance above 80 on desktop.

## 4. Pages (build these 5 fully, mobile-first and responsive)
1. **Home**: hero, announcement bar (free shipping and COD offers), featured categories, new arrivals carousel, 3D storytelling section, bestsellers, "shop by occasion" (wedding, festive, party, daily wear), brand story strip, Instagram feed grid linking to @ishibha.co, testimonials, newsletter signup, trust badges (secure payment, easy returns, handcrafted, pan-India shipping), footer.
2. **Category / Shop** (`/shop` and `/shop/[category]`): breadcrumb, product grid, **filters** (category, price range slider, size, colour swatches, fabric, occasion, availability, discount), **sort** (new, price low-high, high-low, popularity), active filter chips with "clear all", product count, pagination or "load more", mobile filter drawer, skeleton loaders, quick-view modal, wishlist heart, and a hover image swap on cards.
3. **Product detail** (`/product/[slug]`): image gallery with zoom and 3D spin, price with discount badge, size selector plus size guide modal, colour selector, quantity, **Add to cart** and **Buy now**, pincode delivery check (mock), accordion for details, fabric and care, shipping and returns, reviews with ratings, "complete the look" and related products, sticky add-to-cart bar on mobile, and a WhatsApp enquiry button.
4. **Cart** (slide-out drawer plus full `/cart` page): line items with image, size and colour, quantity stepper, remove, move to wishlist, coupon code box (demo codes: `ISHIBHA10`, `WELCOME15`), order summary (subtotal, discount, shipping, GST, total), free-shipping progress bar, and an empty state.
5. **Checkout** (`/checkout`) with order confirmation (`/order/[id]`): contact and shipping address form with validation (India: PIN code, state), shipping method, **payment options**: Razorpay (UPI, cards, netbanking, wallets), plus Cash on Delivery and "Order via WhatsApp". Then a success page with order summary and an animated confirmation.

Also add lightweight sections or pages for About, Contact (form plus map and address placeholders), Shipping and Returns, Privacy, Terms, FAQ, and a wishlist page. Keep them simple, but make sure the links work.

## 5. Commerce functionality
- Fully working cart and wishlist (persisted), coupon logic, tax and shipping calculation, stock limits, and a mini-cart count in the header.
- **Payment gateway**: integrate **Razorpay** in **test mode** with API routes `/api/create-order` and `/api/verify-payment` (signature verification). Read keys from `.env.local` (`NEXT_PUBLIC_RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`) and add a `.env.example`. If keys are missing, fall back to a clearly labelled **"Demo payment simulator"** so the demo still completes end to end. Never hard-code secrets.
- Save orders to a local JSON file or an in-memory store for the demo, and add a simple password-protected `/admin` page (demo only) listing orders and products, to show the client she can manage her store.
- Send nothing externally. Structure the code so the data layer can be swapped for Shopify, Medusa or a real database later, and note that in the README.

## 6. Business and marketing features the client needs
- SEO: per-page metadata, Open Graph tags, sitemap and robots, JSON-LD Product schema, semantic HTML, alt text.
- Social: Instagram link and feed section, WhatsApp floating button, share buttons on products.
- Conversion: a first-visit discount popup (once per session), low-stock badges, "New" and "Bestseller" tags, recently viewed products, and a back-in-stock or notify-me form.
- Analytics placeholders (GA4 and Meta Pixel IDs in env), a cookie banner, and a newsletter form (mock submit).
- Footer with contact details, social links, policy links, payment icons and the GST, address and phone placeholders marked clearly as `TODO: confirm with client`.

## 7. Quality bar
- Pixel-polished, consistent spacing, no layout shift, works from 360px to 1920px.
- Accessible: keyboard navigation, focus states, ARIA on drawers and modals, contrast AA.
- Clean, commented, typed code with a sensible folder structure (`app/`, `components/`, `lib/`, `store/`, `data/`).
- No console errors or warnings. Run `npm run build` and `npm run lint` and fix everything.
- Use Playwright or the browser to test the full flow: Home → Category with filters → Product → Add to cart → Cart → Checkout → Payment → Confirmation. Take screenshots at desktop and mobile widths and fix anything that looks off.

## 8. Deliverables
- The complete working project, with a README covering setup, env variables, how to switch Razorpay from test to live, how to add or edit products, and how to deploy to Vercel.
- A short list of what is demo-only versus what needs work before going live.

Start by writing a brief plan (file structure and build order), then implement step by step. Ask me only if something is truly blocking, and otherwise make sensible choices and note them.
