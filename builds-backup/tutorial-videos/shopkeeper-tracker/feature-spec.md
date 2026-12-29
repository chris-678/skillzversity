# Shopkeeper Sales & Stock Tracker — Feature Spec (Brainstorm Draft)

Series: Learn FlutterFlow by Building Projects — Project 1 (problem-first)
Status: brainstorming, builds on hold until Chris approves (2026-12-16)

## The problem
A shopkeeper sells all day but cannot answer three questions at night:
1. How much did I sell today?
2. How much profit did I actually make?
3. Which products are about to finish?

Paper notebooks and memory fail at all three. This app replaces the notebook.

## Core features (the tutorial build)

### 1. Dashboard (Home)
- Today's total sales (money in today)
- Today's profit (selling price minus cost price, summed)
- Low-stock count with a warning badge (e.g., "3 products running low")
- Quick button: Record Sale
- Today's recent sales list (latest first)

### 2. Products
- Add product: name, cost price, selling price, opening stock quantity, category (e.g., Food, Drinks, Household, Personal Care, Other)
- Product list: name, selling price, stock left, category tag
- Stock status colors: green = healthy, amber = low (5 or fewer), red = out of stock (0)
- Edit product (change price or correct stock)
- Restock: add quantity to an existing product
- Search products by name
- Delete product (with confirmation)

### 3. Record a Sale (the heart of the app)
- Pick product from list (searchable)
- Quantity stepper (+ / −)
- Price auto-fills from the product; total calculates live (qty × price)
- Payment method: Cash / Transfer / POS
- Save sale → stock automatically reduces by quantity sold
- Guard: cannot sell more than stock available (friendly message if attempted)
- Optional customer name (for credit sales — see Debtors below)

### 4. Sales History
- List of all sales: product, quantity, amount, payment method, time
- Filter: Today / This Week / All
- Delete a wrong entry (stock returns automatically)
- Daily totals at the top of each filter

### 5. Low Stock Alerts
- Dedicated list of products at or below the low-stock threshold
- "Restock" shortcut from each low-stock item
- Threshold set per product (default 5)

### 6. Profit View
- Total profit today / this week
- Best-selling product (by quantity)
- Simple per-category sales breakdown (text bars, beginner-friendly — no chart library needed)

## Debtors (Credit Book) — recommended include
A very real Nigerian shop problem: "Madam, I go pay tomorrow."
- Record a credit sale with customer name and amount owed
- Debtors list: name, amount owed, date
- Mark as paid (moves to sales history as completed)
- Total outstanding credit on the dashboard

## FlutterFlow skills this project teaches
- Widgets & layout: AppBar, Cards, ListView, Rows/Columns, buttons, FAB
- Properties panel: colors, padding, border radius, text styles
- Page state + app state variables
- Data Types (Product, Sale) and lists of data
- Generate Dynamic Children (product list, sales list)
- Forms: TextFields, dropdowns, number steppers, validation messages
- Actions: navigate between pages, update state (add/remove/update list items), conditional logic (stock guard, status colors)
- Calculations: totals, profit = (sell − cost) × qty, live total preview
- Conditional visibility: empty states, low-stock badges
- Search & filter on lists
- Test Mode: verify add → sell → stock drops → profit updates

## Deliberately OUT of Project 1 (later lessons)
- Online payments / POS integration
- User accounts, staff logins, multi-shop
- Cloud database sync (Firebase) — Project 1 keeps data in app state so beginners master state first; persistence becomes its own lesson
- Barcode scanning
- Printed receipts (WhatsApp receipt share can be a stretch feature)
- Charts library (text bars teach the same idea simpler)

## Stretch features (if the video needs a "Part 2")
- WhatsApp receipt: send sale summary to customer via WhatsApp link
- Weekly report share (copy summary text)
- Expense logging (shop expenses vs sales = true profit)
- Product photos

## Sample data (seeded for the demo)
- Instant Noodles — cost $0.80, sell $1.50, stock 40, Food
- Cola 500ml — cost $1.00, sell $1.75, stock 24, Drinks
- Milk Tin — cost $2.50, sell $3.50, stock 12, Food
- Detergent 900g — cost $6.00, sell $9.00, stock 6, Household
- Body Lotion — cost $8.00, sell $12.00, stock 3, Personal Care (shows low-stock amber)
- Pain Relief Pack — cost $2.00, sell $4.00, stock 0, Health (shows out-of-stock red)

Currency: USD ($) simulation throughout (Chris, 2026-12-16) — all price samples simulate USD for a global audience.

## Music bed (locked 2026-12-16)
Chris approved the composed tutorial bed: soft electric piano + warm pads + brushed beat, 85 BPM, gentle swell in first 10s, mixed 15-20 dB under voice. File: music/tutorial-bed-45s.mp3 (45s Short version; extend/loop for the long tutorial at assembly). Runway music generation needs a paid plan — bed was composed locally at zero cost. Short v2 (preview cut, first 10s = full app might) approved 2026-12-16: shorts-45s-script-v2.md. All price samples simulate USD.

## Hook (locked 2026-12-16)
Hook 1 — The 5-Second Demo. Visual: finished app records a sale live; stock drops, profit updates instantly. Narration: "Watch this. One sale... and the app already knows my profit, my stock, everything. No notebook. In the next fifteen minutes, you will build this exact app in FlutterFlow. No code. Let's go." Shorts cut opens with Hook 3's question ("You sold all day... so where is the money?").

## Narration voice (locked — Sample B)
Chris selected Sample B on 2026-12-17 (15:19 EST), confirming his 2026-12-16 lock: clear mid-range male, professional tutorial tone (avocado_v2:qvd_02126). Sample B narrates all tutorials over the locked 85 BPM music bed. Chris corrected the supervising assistant the same day (15:10 EST) that he never authorized his cloned voice (Variant A) for tutorials — do NOT narrate with any clone of Chris's voice without his explicit authorization. Pace target 130-140 wpm with pauses after new concepts.

## Recording standard (Chris, 2026-12-16)
- Looks like a full screen share: entire FlutterFlow workspace always visible — toolbar, left rail/panels (Widget Tree, Add Widget, Pages, State, Data Types, API Calls, Theme), canvas + device preview, Properties/Actions panels, Chris's avatar.
- Orientation at all times: viewers always know where they are in FlutterFlow and what is being done. Orientation shots on arriving anywhere new; page/panel navigation moments captured; landmark full-workspace shots at each phase; capture log carries plain-words location + "what we're doing" per shot for narration.
- Human cursor: glides between logged click targets with click pulses; brief punch-in zooms return to full screen.
