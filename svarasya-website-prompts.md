# Svarasya Silk & Sarees: website + admin panel prompts

Paste these into Claude in VS Code **one at a time**. Wait until each part works before you paste the next one.

---

## Prompt 0: Setup (paste this first)

```
I am building a demo e-commerce/catalogue website for a client: "Svarasya Silk & Sarees" (स्वारस्य सिल्क अँड सारीज), a saree shop in Pune. I'll show it to the client, so it must look premium and work on mobile.

If an "Ishibha" website project exists in this workspace, study its folder structure, components and admin panel, and reuse the same architecture. Re-theme it for this brand. Don't copy Ishibha's branding or content.

Tech stack (unless reusing Ishibha's):
- Next.js 14 (App Router) + TypeScript + Tailwind CSS
- Prisma + SQLite for the demo, so it's easy to switch to PostgreSQL later
- Product images stored in /public/uploads for now
- next-auth (credentials) or a simple JWT cookie for admin login
- framer-motion for gentle animations

Brand details:
- Name: Svarasya Silk and Sarees. Marathi name: स्वारस्य सिल्क अँड सारीज
- Address: Shalimar Lodge, 713, RB Kumthekar Road, Sadashiv Peth, Pune, Maharashtra 411030 (near Shalimar Lodge)
- Phone / WhatsApp: +91 70300 09054
- Instagram: @svarasya.silk24
- Google rating: 5.0 ★
- Specialty: Kanjeevaram, Paithani and Nalli-style pure silk sarees
- Tagline idea: "Something timeless is arriving in Pune…"

Design theme (from their shop banner):
- Deep maroon / wine background (#5A0F1E, #7A1530), rich gold accents (#D4AF37, #F3D27A), and magenta/rose pink silk highlights (#C2185B)
- Elegant serif for headings (Playfair Display or Cormorant Garamond) and a Devanagari font (Tiro Devanagari Marathi or Yatra One) for Marathi text
- Gold thin-line dividers, lotus/floral ornaments, a soft silk-drape texture, and peony flower motifs
- Luxurious, traditional and festive, but clean and not cluttered

Set up the project, install dependencies, create the Prisma schema (below), seed the database, and give me the commands to run it.

Prisma models:
- Category: id, name, nameMarathi, slug, description, image, sortOrder, isActive, createdAt
- Product: id, name, slug, description, price, mrp (for showing a discount), fabric, color, occasion, sku, stock, images (JSON array), isFeatured, isNewArrival, isActive, categoryId, createdAt, updatedAt
- Enquiry: id, name, phone, message, productId (optional), createdAt
- Banner: id, title, subtitle, image, link, sortOrder, isActive
- AdminUser: id, email, passwordHash

Seed these 5 categories (from their banner):
1. Wedding Sarees (विवाह साड्या)
2. Traditional Sarees (पारंपारिक साड्या)
3. Festival Collection (महोत्सव कलेक्शन)
4. Designer Sarees (डिझायनर साड्या)
5. Gifting Sarees (गिफ्टींग साड्या)

Seed 3–4 sample products per category with realistic Indian names and ₹ prices (₹4,999 to ₹65,000), using placeholder images. Seed an admin user from .env (ADMIN_EMAIL, ADMIN_PASSWORD).
```

## Prompt 1: Public website

```
Now build the public website pages, all fully responsive (mobile-first) and using the Svarasya brand theme.

1. Header: logo text "स्वारस्य | Svarasya Silk & Sarees" in gold on maroon, a menu (Home, Collections dropdown that loads categories from the DB, New Arrivals, About, Visit Store, Contact), a search icon, and a WhatsApp button. Sticky, with a mobile hamburger menu.
2. Home page:
   - Hero slider from the Banner table, with the message "Something timeless is arriving in Pune…", a gold CTA "Explore Collection", and a slow fade/zoom animation
   - "Shop by Occasion": the 5 category cards with English + Marathi names, gold borders and a hover zoom
   - Featured Sarees grid (isFeatured)
   - New Arrivals carousel
   - "Why Svarasya": pure silk, handpicked weaves, trusted Pune store, 5.0★ Google rating
   - Instagram strip linking to @svarasya.silk24
   - "Visit Our Store" section with the address, an embedded Google Map of 713 RB Kumthekar Rd, Sadashiv Peth, Pune, plus Call and Get Directions buttons
   - Testimonials
3. Category page /collections/[slug]: product grid with filters (price range, fabric, color) and sorting (newest, price low→high, high→low)
4. Product page /product/[slug]: image gallery with zoom, name, price with MRP strikethrough and % off, fabric/color/occasion details, "Enquire on WhatsApp" (opens wa.me/917030009054 with the product name, price and link pre-filled), "Call Now", and related products
5. Search page
6. About page (a family-run Pune saree store with a passion for timeless silk weaves), a Contact page with an enquiry form that saves to the Enquiry table, and a Store Visit page
7. Footer: address, phone, Instagram, category links, store timings placeholder, © Svarasya Silk and Sarees
8. A floating WhatsApp button on every page
9. SEO: page titles and meta descriptions targeting "silk sarees in Sadashiv Peth Pune", "Kanjeevaram sarees Pune", "wedding sarees Pune"; Open Graph tags; sitemap.xml; LocalBusiness JSON-LD schema with the address, phone and rating

No online payment for now: it's an enquiry/WhatsApp-order catalogue. Keep the code clean so a cart and Razorpay can be added later.
```

## Prompt 2: Admin panel

```
Now build a secure admin panel at /admin with the same maroon & gold theme, in a clean dashboard style.

1. Login page at /admin/login (email + password from the AdminUser table). Protect every /admin route and admin API with middleware.
2. Sidebar: Dashboard, Categories, Products, Banners, Enquiries, Settings, Logout. Mobile friendly, so the owner can add products from their phone.
3. Dashboard: total products, total categories, out-of-stock count, new enquiries this week, recent products and recent enquiries.
4. Categories (full CRUD):
   - List with image, English + Marathi name, product count, active toggle, and drag-or-number sort order
   - Add/Edit form: name, Marathi name, auto-generated slug, description, image upload with preview, active toggle
   - Block deleting a category that still has products (show a warning)
5. Products (full CRUD, category-wise):
   - Table with thumbnail, name, category, price, stock, featured/new/active toggles, Edit and Delete
   - A category filter dropdown at the top plus a search box, so the admin can see products category by category, with pagination
   - Add/Edit form: name, slug, category dropdown, description, price, MRP, fabric (Kanjeevaram, Paithani, Banarasi, Soft Silk, Tussar, Organza, Other), color, occasion, SKU, stock, isFeatured, isNewArrival, isActive
   - Multiple image upload (up to 6) with drag-to-reorder, a "set as main image" option and delete per image. Compress/resize images on upload (sharp).
   - "Duplicate product" button for quickly adding similar sarees
6. Banners: CRUD for the home page slider images.
7. Enquiries: list of contact/product enquiries with a WhatsApp reply button, mark-as-read, and CSV export.
8. Settings: store phone, WhatsApp number, address, Instagram link and store timings, editable and used across the site instead of hard-coded values.
9. Validate every form with zod, show toast messages for success and error, and ask for confirmation before any delete.

After building, run the app, test adding a category and a product with images from the admin panel, and confirm they show up on the public website.
```

## Prompt 3: Polish before the client demo (optional)

```
Polish the site for a client demo: check every page at mobile (375px), tablet and desktop widths, fix any layout issues, add loading skeletons, a custom 404 page in the brand theme, smooth page transitions, and image lazy-loading. Make sure Lighthouse performance and SEO are above 90. Then write a short README covering how to run it, the admin login, and how to deploy it to Vercel (switching to PostgreSQL/Supabase and Cloudinary for images in production).
```

---

## Before the demo

- Replace the placeholder images with real photos from their Instagram, @svarasya.silk24. Ask the client's permission first.
- Their banner image works well as the hero background. Save it to `/public/banner.jpg` and tell Claude to use it in the hero.
- Get their logo, store timings and real product prices from the client so you can drop them in.
