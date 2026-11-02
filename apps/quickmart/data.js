// Sample catalogue for the QuickMart prototype. Prices are in INR.
// "img" is an emoji so the prototype needs no image assets.
window.QM_DATA = {
  categories: [
    { id: "fruits-veg", name: "Fruits & Vegetables", img: "🥦", tint: "#e7f6ec" },
    { id: "dairy", name: "Dairy, Bread & Eggs", img: "🥛", tint: "#eef3fc" },
    { id: "snacks", name: "Snacks & Munchies", img: "🍿", tint: "#fdf1e6" },
    { id: "drinks", name: "Cold Drinks & Juices", img: "🧃", tint: "#fceef3" },
    { id: "breakfast", name: "Breakfast & Instant Food", img: "🥣", tint: "#f4effc" },
    { id: "staples", name: "Atta, Rice & Dal", img: "🌾", tint: "#f8f4e3" },
    { id: "sweets", name: "Sweet Tooth", img: "🍫", tint: "#fbece8" },
    { id: "personal", name: "Personal Care", img: "🧴", tint: "#e8f6f7" },
    { id: "cleaning", name: "Cleaning Essentials", img: "🧽", tint: "#eef6e6" },
    { id: "baby", name: "Baby Care", img: "🍼", tint: "#fdf3f7" }
  ],
  products: [
    // Fruits & Vegetables
    { id: 1, cat: "fruits-veg", sub: "Fresh Fruits", name: "Banana (Robusta)", size: "6 pcs", price: 42, mrp: 55, img: "🍌" },
    { id: 2, cat: "fruits-veg", sub: "Fresh Fruits", name: "Shimla Apple", size: "4 pcs (approx. 600 g)", price: 129, mrp: 160, img: "🍎" },
    { id: 3, cat: "fruits-veg", sub: "Fresh Fruits", name: "Nagpur Orange", size: "1 kg", price: 98, mrp: 120, img: "🍊" },
    { id: 4, cat: "fruits-veg", sub: "Fresh Fruits", name: "Green Grapes", size: "500 g", price: 79, mrp: 99, img: "🍇" },
    { id: 5, cat: "fruits-veg", sub: "Fresh Fruits", name: "Watermelon", size: "1 pc (approx. 2 kg)", price: 69, mrp: 85, img: "🍉" },
    { id: 6, cat: "fruits-veg", sub: "Fresh Vegetables", name: "Onion", size: "1 kg", price: 39, mrp: 52, img: "🧅" },
    { id: 7, cat: "fruits-veg", sub: "Fresh Vegetables", name: "Tomato (Hybrid)", size: "500 g", price: 24, mrp: 32, img: "🍅" },
    { id: 8, cat: "fruits-veg", sub: "Fresh Vegetables", name: "Potato", size: "1 kg", price: 35, mrp: 45, img: "🥔" },
    { id: 9, cat: "fruits-veg", sub: "Fresh Vegetables", name: "Carrot (Ooty)", size: "500 g", price: 32, mrp: 40, img: "🥕" },
    { id: 10, cat: "fruits-veg", sub: "Fresh Vegetables", name: "Broccoli", size: "1 pc (approx. 250 g)", price: 59, mrp: 75, img: "🥦" },
    { id: 11, cat: "fruits-veg", sub: "Herbs & Leafy", name: "Coriander Leaves", size: "100 g", price: 12, mrp: 18, img: "🌿" },
    { id: 12, cat: "fruits-veg", sub: "Herbs & Leafy", name: "Green Chilli", size: "100 g", price: 10, mrp: 15, img: "🌶️" },
    { id: 13, cat: "fruits-veg", sub: "Herbs & Leafy", name: "Lemon", size: "4 pcs", price: 20, mrp: 28, img: "🍋" },

    // Dairy, Bread & Eggs
    { id: 20, cat: "dairy", sub: "Milk", name: "Toned Milk", size: "500 ml", price: 28, mrp: 28, img: "🥛" },
    { id: 21, cat: "dairy", sub: "Milk", name: "Full Cream Milk", size: "1 L", price: 68, mrp: 68, img: "🥛" },
    { id: 22, cat: "dairy", sub: "Curd & Paneer", name: "Fresh Dahi", size: "400 g", price: 35, mrp: 40, img: "🥣" },
    { id: 23, cat: "dairy", sub: "Curd & Paneer", name: "Malai Paneer", size: "200 g", price: 89, mrp: 99, img: "🧀" },
    { id: 24, cat: "dairy", sub: "Butter & Cheese", name: "Salted Butter", size: "100 g", price: 58, mrp: 60, img: "🧈" },
    { id: 25, cat: "dairy", sub: "Butter & Cheese", name: "Cheese Slices", size: "10 slices", price: 145, mrp: 160, img: "🧀" },
    { id: 26, cat: "dairy", sub: "Bread & Eggs", name: "Brown Bread", size: "400 g", price: 50, mrp: 55, img: "🍞" },
    { id: 27, cat: "dairy", sub: "Bread & Eggs", name: "Farm Eggs", size: "6 pcs", price: 54, mrp: 60, img: "🥚" },
    { id: 28, cat: "dairy", sub: "Bread & Eggs", name: "Pav Buns", size: "6 pcs", price: 30, mrp: 35, img: "🥯" },

    // Snacks
    { id: 40, cat: "snacks", sub: "Chips & Crisps", name: "Classic Salted Chips", size: "90 g", price: 30, mrp: 30, img: "🥔" },
    { id: 41, cat: "snacks", sub: "Chips & Crisps", name: "Masala Potato Chips", size: "90 g", price: 30, mrp: 30, img: "🌶️" },
    { id: 42, cat: "snacks", sub: "Namkeen", name: "Aloo Bhujia", size: "400 g", price: 99, mrp: 115, img: "🥨" },
    { id: 43, cat: "snacks", sub: "Namkeen", name: "Roasted Peanuts", size: "200 g", price: 55, mrp: 65, img: "🥜" },
    { id: 44, cat: "snacks", sub: "Popcorn & Nachos", name: "Butter Popcorn (Ready to Cook)", size: "3 packs", price: 75, mrp: 90, img: "🍿" },
    { id: 45, cat: "snacks", sub: "Popcorn & Nachos", name: "Cheese Nachos", size: "150 g", price: 65, mrp: 80, img: "🧀" },
    { id: 46, cat: "snacks", sub: "Biscuits", name: "Cream Biscuits", size: "120 g", price: 30, mrp: 35, img: "🍪" },

    // Drinks
    { id: 60, cat: "drinks", sub: "Soft Drinks", name: "Cola", size: "750 ml", price: 40, mrp: 45, img: "🥤" },
    { id: 61, cat: "drinks", sub: "Soft Drinks", name: "Lemon Soda", size: "750 ml", price: 40, mrp: 45, img: "🍋" },
    { id: 62, cat: "drinks", sub: "Juices", name: "Mixed Fruit Juice", size: "1 L", price: 110, mrp: 130, img: "🧃" },
    { id: 63, cat: "drinks", sub: "Juices", name: "Tender Coconut Water", size: "200 ml", price: 45, mrp: 50, img: "🥥" },
    { id: 64, cat: "drinks", sub: "Energy & More", name: "Cold Coffee", size: "200 ml", price: 60, mrp: 65, img: "🧋" },
    { id: 65, cat: "drinks", sub: "Energy & More", name: "Packaged Drinking Water", size: "1 L", price: 20, mrp: 20, img: "💧" },

    // Breakfast & Instant
    { id: 80, cat: "breakfast", sub: "Noodles & Pasta", name: "Masala Instant Noodles", size: "4 x 70 g", price: 56, mrp: 60, img: "🍜" },
    { id: 81, cat: "breakfast", sub: "Noodles & Pasta", name: "Penne Pasta", size: "500 g", price: 89, mrp: 110, img: "🍝" },
    { id: 82, cat: "breakfast", sub: "Cereals", name: "Corn Flakes", size: "475 g", price: 165, mrp: 195, img: "🥣" },
    { id: 83, cat: "breakfast", sub: "Cereals", name: "Rolled Oats", size: "1 kg", price: 179, mrp: 210, img: "🌾" },
    { id: 84, cat: "breakfast", sub: "Spreads", name: "Peanut Butter (Crunchy)", size: "340 g", price: 149, mrp: 180, img: "🥜" },
    { id: 85, cat: "breakfast", sub: "Spreads", name: "Mixed Fruit Jam", size: "500 g", price: 135, mrp: 150, img: "🍓" },
    { id: 86, cat: "breakfast", sub: "Tea & Coffee", name: "Premium Tea Leaves", size: "250 g", price: 140, mrp: 160, img: "🍵" },
    { id: 87, cat: "breakfast", sub: "Tea & Coffee", name: "Instant Coffee", size: "50 g", price: 175, mrp: 190, img: "☕" },

    // Staples
    { id: 100, cat: "staples", sub: "Atta & Flours", name: "Whole Wheat Atta", size: "5 kg", price: 245, mrp: 290, img: "🌾" },
    { id: 101, cat: "staples", sub: "Atta & Flours", name: "Besan", size: "500 g", price: 62, mrp: 75, img: "🌾" },
    { id: 102, cat: "staples", sub: "Rice", name: "Basmati Rice", size: "1 kg", price: 139, mrp: 175, img: "🍚" },
    { id: 103, cat: "staples", sub: "Rice", name: "Sona Masoori Rice", size: "5 kg", price: 365, mrp: 420, img: "🍚" },
    { id: 104, cat: "staples", sub: "Dals & Pulses", name: "Toor Dal", size: "1 kg", price: 159, mrp: 190, img: "🫘" },
    { id: 105, cat: "staples", sub: "Dals & Pulses", name: "Moong Dal", size: "500 g", price: 79, mrp: 95, img: "🫘" },
    { id: 106, cat: "staples", sub: "Oil & Ghee", name: "Sunflower Oil", size: "1 L", price: 145, mrp: 170, img: "🫒" },
    { id: 107, cat: "staples", sub: "Oil & Ghee", name: "Desi Ghee", size: "500 ml", price: 315, mrp: 340, img: "🧈" },
    { id: 108, cat: "staples", sub: "Salt & Sugar", name: "Iodised Salt", size: "1 kg", price: 26, mrp: 28, img: "🧂" },

    // Sweets
    { id: 120, cat: "sweets", sub: "Chocolates", name: "Milk Chocolate Bar", size: "50 g", price: 50, mrp: 55, img: "🍫" },
    { id: 121, cat: "sweets", sub: "Chocolates", name: "Dark Chocolate 70%", size: "100 g", price: 120, mrp: 140, img: "🍫" },
    { id: 122, cat: "sweets", sub: "Ice Cream", name: "Vanilla Ice Cream Tub", size: "700 ml", price: 180, mrp: 210, img: "🍨" },
    { id: 123, cat: "sweets", sub: "Ice Cream", name: "Choco Bar", size: "1 pc", price: 30, mrp: 30, img: "🍦" },
    { id: 124, cat: "sweets", sub: "Indian Sweets", name: "Gulab Jamun Tin", size: "1 kg", price: 195, mrp: 230, img: "🍡" },
    { id: 125, cat: "sweets", sub: "Indian Sweets", name: "Kaju Katli", size: "250 g", price: 299, mrp: 340, img: "🔶" },

    // Personal care
    { id: 140, cat: "personal", sub: "Bath & Body", name: "Neem Bathing Soap", size: "4 x 100 g", price: 135, mrp: 160, img: "🧼" },
    { id: 141, cat: "personal", sub: "Bath & Body", name: "Body Wash", size: "250 ml", price: 199, mrp: 250, img: "🧴" },
    { id: 142, cat: "personal", sub: "Hair Care", name: "Anti-Dandruff Shampoo", size: "340 ml", price: 289, mrp: 340, img: "🧴" },
    { id: 143, cat: "personal", sub: "Oral Care", name: "Herbal Toothpaste", size: "150 g", price: 95, mrp: 110, img: "🪥" },
    { id: 144, cat: "personal", sub: "Oral Care", name: "Toothbrush (Soft)", size: "2 pcs", price: 60, mrp: 80, img: "🪥" },

    // Cleaning
    { id: 160, cat: "cleaning", sub: "Detergents", name: "Detergent Powder", size: "1 kg", price: 120, mrp: 140, img: "🧺" },
    { id: 161, cat: "cleaning", sub: "Detergents", name: "Liquid Detergent", size: "1 L", price: 210, mrp: 245, img: "🧴" },
    { id: 162, cat: "cleaning", sub: "Dishwash", name: "Dishwash Gel (Lemon)", size: "750 ml", price: 155, mrp: 175, img: "🍋" },
    { id: 163, cat: "cleaning", sub: "Dishwash", name: "Scrub Pads", size: "3 pcs", price: 45, mrp: 55, img: "🧽" },
    { id: 164, cat: "cleaning", sub: "Floor & Surface", name: "Floor Cleaner", size: "1 L", price: 189, mrp: 220, img: "🧹" },
    { id: 165, cat: "cleaning", sub: "Floor & Surface", name: "Garbage Bags (Medium)", size: "30 bags", price: 99, mrp: 120, img: "🗑️" },

    // Baby care
    { id: 180, cat: "baby", sub: "Diapers & Wipes", name: "Baby Diapers (M)", size: "42 pcs", price: 649, mrp: 799, img: "👶" },
    { id: 181, cat: "baby", sub: "Diapers & Wipes", name: "Baby Wipes", size: "72 pcs", price: 149, mrp: 199, img: "🧻" },
    { id: 182, cat: "baby", sub: "Baby Food", name: "Rice Cereal (6m+)", size: "300 g", price: 225, mrp: 250, img: "🍼" },
    { id: 183, cat: "baby", sub: "Bath & Skin", name: "Baby Lotion", size: "200 ml", price: 179, mrp: 210, img: "🧴" }
  ],
  addresses: [
    { id: "home", label: "Home", line: "Flat 302, Green Park Apartments, Sector 21" },
    { id: "work", label: "Work", line: "4th Floor, Tech Plaza, MG Road" }
  ]
};
