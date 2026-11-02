# QuickMart (prototype)

A clickable quick-commerce grocery prototype: browse categories, search, add to cart, log in with a phone OTP, check out and watch the order being tracked.

It has nothing to do with SADMS. It is plain HTML/CSS/JS with no build step and no `package.json`, so it is not part of the npm workspaces.

## Run it
Open `index.html` in a browser (double-click it on a Mac), or serve the folder:

```bash
cd apps/quickmart && python3 -m http.server 8080   # then open http://localhost:8080
```

## What works
- Home: banner, offers, category grid, product rails
- Category pages: sub-category sidebar and sorting
- Live search with trending searches
- Product details with similar products
- Cart drawer: quantity steppers, free-delivery progress, bill details, rider tip
- Login with a mobile number and OTP (any 4 digits work)
- Checkout: change or add an address, delivery instructions, payment method
- Order tracking: status steps, a moving rider and an ETA. It runs fast, about 1 minute from order to delivery
- My orders, with "Order again"

## Prototype limits
- No backend. Cart, addresses, login and orders are saved in the browser's localStorage.
- Payments and OTPs are simulated.
- Products are sample data in `data.js`, with emoji instead of photos.

## Files
`index.html` (layout) · `styles.css` (look; light and dark mode) · `data.js` (catalogue) · `app.js` (all logic and screens)
