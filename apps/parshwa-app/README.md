# Parshwa Trading Company: home delivery app (prototype)

An online shopping app for households. Customers browse products, add them to a cart, log in with their mobile number, choose a delivery time and track the order until it arrives.

It is **completely separate from SADMS**. It has its own products and its own prices, and orders stay in this app. It lives in this repository only as a standalone folder: plain HTML/CSS/JS with no build step and no `package.json`, so it is not part of the npm workspaces and nothing in SADMS uses it.

## Run it
Open `index.html` in a browser (double-click it on a Mac), or serve the folder:

```bash
cd apps/parshwa-app && python3 -m http.server 8080   # then open http://localhost:8080
```

## Delivery and charges
Set at the top of `app.js`:

| Rule | Value |
|---|---|
| Delivery times | 2-hour slots, 8 AM – 10 PM, every day; today's slots need 1 hour notice; book up to 3 days ahead |
| Delivery charge | ₹30, free when items total is ₹199 or more |
| Handling charge | ₹4 per order |
| Small cart charge | ₹20 when items total is below ₹99 |
| Minimum order | none |
| Tip | optional: ₹20 / ₹30 / ₹50, all to the delivery partner |
| Payment | UPI, card, cash on delivery |

## What works
- Home page: banner, categories, brands and a product row for each category
- Category pages: filter by brand and sort by price or discount
- Search by product name, brand or category
- Product details with price, MRP and % off
- Cart: quantity steppers, free-delivery progress, full bill and tip
- Login with a mobile number and OTP (any 4 digits work in the prototype)
- Checkout: delivery address, delivery time, a note for the delivery partner, tip, payment method
- Order status: Placed → Confirmed → Packed → Out for delivery → Delivered
- My orders, with "Order again"

## Products and prices
`data.js` holds the catalogue and this app's own selling prices: 22 products across 8 categories. Edit it directly, or build it from a spreadsheet:

1. Save your product list as a CSV with these columns: `sku, name, category, brand, price, mrp`, plus optional `size` and `emoji`. `price` is what the customer pays in this app.
2. Run:
   ```bash
   cd apps/parshwa-app && node import-products.mjs /path/to/products.csv
   ```
   This rewrites `data.js` and lists any rows it skipped.

## Prototype limits
- No backend yet. Cart, addresses, login and orders are saved only in the customer's own browser, so the business can't see orders yet.
- Payments and OTPs are simulated, and order status moves forward automatically about once every 10 seconds so each step can be seen.
- Product pictures are emoji placeholders.

## Files
`index.html` (layout) · `styles.css` (look; light and dark mode) · `data.js` (company name, products and prices) · `app.js` (screens, rules and logic) · `import-products.mjs` (CSV → `data.js`)
