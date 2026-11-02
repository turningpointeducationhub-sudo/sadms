// Product catalogue for the Parshwa Trading Company delivery app.
// Taken from the SADMS product master (categories, brands, SKUs, MRP and retailer price).
// "price" is the SADMS retailer price (PTR); "mrp" is the printed MRP. Prices in INR, GST inclusive.
// To load your full live catalogue, see README.md ("Load your SADMS products").
window.QM_DATA = {
  company: {
    name: "Parshwa Trading Company",
    short: "Parshwa",
    tagline: "Your trusted distributor, delivered to your door"
  },
  categories: [
    { id: "BEV", name: "Beverages", img: "🍵", tint: "#fdf1e6" },
    { id: "SNCK", name: "Snacks & Namkeen", img: "🥨", tint: "#fbece8" },
    { id: "BISC", name: "Biscuits & Cookies", img: "🍪", tint: "#f8f4e3" },
    { id: "CONF", name: "Confectionery", img: "🍬", tint: "#fceef3" },
    { id: "DAIR", name: "Dairy Products", img: "🥛", tint: "#eef3fc" },
    { id: "STPL", name: "Staples & Grains", img: "🌾", tint: "#f4effc" },
    { id: "PCARE", name: "Personal Care", img: "🧴", tint: "#e8f6f7" },
    { id: "HCARE", name: "Home Care", img: "🧽", tint: "#eef6e6" }
  ],
  products: [
    { sku: "BEV-0001", cat: "BEV", brand: "Tata Consumer", name: "Tata Tea Gold", size: "250 g", price: 164, mrp: 190, img: "🍵" },
    { sku: "BEV-0002", cat: "BEV", brand: "Nestle", name: "Nescafe Classic", size: "50 g", price: 158, mrp: 180, img: "☕" },
    { sku: "BEV-0003", cat: "BEV", brand: "Amul", name: "Amul Kool Kesar", size: "180 ml", price: 21, mrp: 25, img: "🥤" },
    { sku: "BISC-0001", cat: "BISC", brand: "Parle", name: "Parle-G Gold", size: "1 kg", price: 102, mrp: 120, img: "🍪" },
    { sku: "BISC-0002", cat: "BISC", brand: "Britannia", name: "Britannia Good Day", size: "200 g", price: 36, mrp: 45, img: "🍪" },
    { sku: "BISC-0003", cat: "BISC", brand: "Britannia", name: "Britannia Marie Gold", size: "250 g", price: 29, mrp: 35, img: "🍘" },
    { sku: "SNCK-0001", cat: "SNCK", brand: "Haldiram", name: "Haldiram Aloo Bhujia", size: "200 g", price: 48, mrp: 55, img: "🥨" },
    { sku: "SNCK-0002", cat: "SNCK", brand: "Parle", name: "Kurkure Masala Munch", size: "90 g", price: 18, mrp: 20, img: "🌶️" },
    { sku: "SNCK-0003", cat: "SNCK", brand: "Haldiram", name: "Haldiram Bhujia Sev", size: "1 kg", price: 212, mrp: 240, img: "🥨" },
    { sku: "CONF-0001", cat: "CONF", brand: "Nestle", name: "Nestle Munch", size: "32 g", price: 9.2, mrp: 10, img: "🍫" },
    { sku: "CONF-0002", cat: "CONF", brand: "Parle", name: "Parle Melody Jar", size: "200 g", price: 88, mrp: 100, img: "🍬" },
    { sku: "DAIR-0001", cat: "DAIR", brand: "Amul", name: "Amul Butter", size: "500 g", price: 262, mrp: 285, img: "🧈" },
    { sku: "DAIR-0002", cat: "DAIR", brand: "Amul", name: "Amul Taaza Milk", size: "1 L", price: 66, mrp: 72, img: "🥛" },
    { sku: "DAIR-0003", cat: "DAIR", brand: "Amul", name: "Amul Cheese Slices", size: "200 g", price: 130, mrp: 150, img: "🧀" },
    { sku: "STPL-0001", cat: "STPL", brand: "Tata Consumer", name: "Tata Salt", size: "1 kg", price: 24, mrp: 28, img: "🧂" },
    { sku: "STPL-0002", cat: "STPL", brand: "Tata Consumer", name: "Tata Sampann Toor Dal", size: "1 kg", price: 172, mrp: 195, img: "🫘" },
    { sku: "STPL-0003", cat: "STPL", brand: "Tata Consumer", name: "Tata Sampann Besan", size: "500 g", price: 64, mrp: 75, img: "🌾" },
    { sku: "PCARE-0001", cat: "PCARE", brand: "Hindustan Unilever", name: "Lux Soft Touch Soap", size: "100 g", price: 38, mrp: 45, img: "🧼" },
    { sku: "PCARE-0002", cat: "PCARE", brand: "Hindustan Unilever", name: "Clinic Plus Shampoo", size: "175 ml", price: 102, mrp: 120, img: "🧴" },
    { sku: "PCARE-0003", cat: "PCARE", brand: "Hindustan Unilever", name: "Close Up Toothpaste", size: "150 g", price: 80, mrp: 95, img: "🪥" },
    { sku: "HCARE-0001", cat: "HCARE", brand: "Hindustan Unilever", name: "Surf Excel Easy Wash", size: "1 kg", price: 140, mrp: 165, img: "🧺" },
    { sku: "HCARE-0002", cat: "HCARE", brand: "Hindustan Unilever", name: "Vim Dishwash Bar", size: "300 g", price: 25, mrp: 30, img: "🍋" }
  ],
  addresses: [
    { id: "home", label: "Shop", line: "Add your shop or home address" }
  ]
};
