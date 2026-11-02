# Parshwa Trading Company: delivery app (prototype)

A customer ordering app for Parshwa Trading Company. Customers browse SADMS products, add them to a cart, log in with their mobile number, choose a delivery slot and track the order until it is delivered.

Delivery is **scheduled**, not instant. Customers choose a morning (9 AM – 1 PM) or evening (3 PM – 7 PM) slot on one of the next three delivery days. Sundays are closed.

It is a standalone folder in the SADMS repo. It is plain HTML/CSS/JS with no build step and no `package.json`, so it is not part of the npm workspaces and does not touch the live SADMS app.

## Run it
Open `index.html` in a browser (double-click it on a Mac), or serve the folder:

```bash
cd apps/quickmart && python3 -m http.server 8080   # then open http://localhost:8080
```

## What works
- Home page: company banner, categories, brands and a product row for each category
- Category pages: filter by brand and sort by price or discount
- Search by product name, brand, category or SKU
- Product details showing MRP, selling price, % off and product code
- Cart: quantity steppers, free-delivery progress (free above ₹500, otherwise ₹40), bill with GST-inclusive prices
- Login with a mobile number and OTP (any 4 digits work in the prototype)
- Checkout: delivery address, delivery slot, a note for the driver, and payment by UPI, cash on delivery or credit account. Orders under ₹100 can't be placed.
- Order status: Placed → Confirmed → Packed → Out for delivery → Delivered, with the expected slot shown
- My orders, with "Order again"

The settings above (free-delivery limit, delivery fee, minimum order, slot times) are constants at the top of `app.js`.

## Products
`data.js` holds the catalogue from the SADMS product master in this repo: 22 products across 8 categories and 7 brands (Amul, Parle, Britannia, Tata, HUL, Nestle, Haldiram). The selling price is the SADMS retailer price (PTR).

### Load your SADMS products
The full live product list is in the SADMS production database, not in this repo. To load it:

1. Export your products from SADMS (or from a spreadsheet) as a CSV with these columns: `sku, name, category, brand, price, mrp`, plus optional `size` and `emoji`.
2. Run:
   ```bash
   cd apps/quickmart && node import-products.mjs /path/to/products.csv
   ```
   This rewrites `data.js` and lists any rows it skipped, for example a row with no price.

## Prototype limits
- No backend yet. Cart, addresses, login and orders are saved only in the browser.
- Orders do not reach SADMS yet. The next step is to send them to the SADMS API (`POST /orders`) and read products from `GET /products`, so stock and prices stay in sync.
- Payments and OTPs are simulated, and the order status moves forward automatically about once every 10 seconds so you can see each step.
- Product pictures are emoji placeholders.

## Files
`index.html` (layout) · `styles.css` (look; light and dark mode) · `data.js` (catalogue and company name) · `app.js` (screens and logic) · `import-products.mjs` (CSV → `data.js`)
