# Shopkeeper Sales & Stock Tracker — Full Tutorial Narration Script (v2, Super-Detailed)

Series: Learn FlutterFlow by Building Projects — Project 1
Narration voice: pending Chris's choice (Sample B narrator, his own recorded narration, or another voice). Chris has not authorized a cloned voice for tutorials; no clone narration is planned. Lines are short and declarative, suiting any candidate voice.
Pace: 130–140 wpm, pauses after new concepts. Music bed: 85 BPM, 15–20 dB under voice.
Recording: full FlutterFlow workspace always visible — toolbar, left rail/panels, canvas + device preview, Properties/Actions panels, Chris's avatar. Brief punch-in zooms on each property being set, always returning to full screen. One [SCREEN] cue per click cluster; full-workspace orientation shot whenever the page or panel changes.
Build state scripted: Stages 1–6 verified (Stage 6 completed 2026-12-17: all 8 flows passed in one fresh Test Mode session with exact values).
FlutterFlow AI tools: none used in Stages 2–6; this script teaches the fully manual path, as built.
Direction (Chris, 2026-12-17): super detailed and clear, no matter the length. Detail and clarity win over runtime.

## Chapters (target timestamps at ~135 wpm, narration only)

| # | Chapter | Starts | Narration words |
|---|---------|--------|-----------------|
| 1 | Hook — the 5-second demo | 0:00 | 99 |
| 2 | What we're building + skills map | 0:44 | 196 |
| 3 | Project setup | 2:11 | 206 |
| 4 | Data types & app state | 3:42 | 313 |
| 5 | Products page | 6:01 | 348 |
| 6 | Product form | 8:36 | 334 |
| 7 | Record a sale | 11:04 | 382 |
| 8 | Dashboard | 13:54 | 279 |
| 9 | Sales history | 15:58 | 266 |
| 10 | Low stock | 17:56 | 246 |
| 11 | Profit view | 19:46 | 258 |
| 12 | Credit book | 21:40 | 272 |
| 13 | Final full test run | 23:41 | 353 |
| 14 | Mistakes beginners make | 26:18 | 293 |
| 15 | Skills recap + next project | 28:28 | 147 |

Total narration: 3,992 words. Counts verified by script (narration lines only, cues/headers excluded). Expected runtime: ~28.5–30.7 minutes of narration at 130–140 wpm (~29.6 min at 135 wpm), plus demo pauses and screen action — plan a ~31–34 minute video. Detail and clarity were prioritized over runtime per Chris's direction.

---

## Chapter 1 — Hook: the 5-second demo (0:00)

**Skill for this chapter:** none yet — watch what the finished app does.

[SCREEN: Full-screen finished app in Test Mode on the Dashboard. Chris's avatar visible. Cursor glides to Record Sale; punch in briefly as the sale completes, then return to full screen.]

Watch this. One sale... and the app already knows my profit, my stock, everything. No notebook. In this video, you will build this exact app in FlutterFlow. No code. Let's go.

[SCREEN: Hold on the Dashboard numbers settling. Punch in on Today's Sales, Today's Profit, and the Cola stock count in turn.]

Two taps. Two Colas, three dollars fifty. Stock drops from twenty-four to twenty-two. Profit updates instantly. Nobody wrote anything down.

[PAUSE]

A shopkeeper sells all day. At night, three questions. How much did I sell? How much profit? What is about to finish? A notebook cannot answer. This app can — and you will build it, click by click. Pause whenever you need. Detail first; speed comes later.

## Chapter 2 — What we're building + skills map (0:44)

**Skill for this chapter:** reading a build plan — knowing the destination before touching a tool.

[SCREEN: Full workspace orientation shot. Cursor tours the left rail panels, the canvas centre, Properties right. Return to full screen.]

We are building a Shopkeeper Sales and Stock Tracker. Eight screens, one job each. The dashboard answers the night-time questions. Products hold what you sell; the form adds and edits them. Record Sale is where money moves; History proves it. Low Stock warns you. Profit tells the truth. The Credit Book remembers who owes you.

[SCREEN: Punch in on the Pages list showing the eight page names, then return to full screen.]

Your skills up front. Widgets — building blocks on screen, bricks in a wall. The Properties panel, where a brick's colour and words change. Data types — templates describing a product. App state — the app's memory, the shopkeeper's memory of the day. Binding — the price tag tied to its shelf. Forms, actions, conditions, calculations, search. Test Mode — running the app to prove it works. I name each skill as we use it, and recap them all at the end.

[SCREEN: Punch in on a price on the canvas, then return to full screen.]

Every price is in US dollars; every number one this app really calculates. Nothing faked. One honest note: every screen was built by hand — no AI builders, no templates — so you see every click that matters, including mistakes we caught and fixed. Those become Chapter 14.

Pause here — your screen should now show the full workspace, and you can name our eight screens.

[PAUSE]

## Chapter 3 — Project setup (2:11)

**Skill for this chapter:** creating a project and finding your way around the workspace.

[SCREEN: FlutterFlow home. Punch in on the New Project button, top right. Click it. Type the name. Click Create.]

What: create a blank project. New Project, top right. Name it exactly: Shopkeeper Sales and Stock Tracker. Create. Why blank? You learn every part yourself — nothing hides inside a template.

[SCREEN: Blank project opens. Full-workspace orientation shot; hold two seconds. Cursor visits each area as named.]

Tour the workspace. Top: the toolbar, with the Test Mode button that runs the app. Left: the panels. Widget Tree shows this screen's blocks in order. Add Widget is where new blocks come from. Pages lists our screens. App State and Data Types hold memory and templates — Chapter 4. Centre: the canvas, your app in a phone frame. Right: Properties, and Actions, where taps get instructions. Move somewhere new in this video, and I show this full screen first.

[SCREEN: Punch in on the Pages panel. Click Add Page; type "Dashboard"; confirm. Repeat visibly for each of the eight pages.]

Add eight empty pages: Dashboard, Products, Product Form, Record Sale, Sales History, Low Stock, Profit, Debtors. A page is one screen — one room in the shop. Empty pages now give us a map; we fill each room in turn.

[SCREEN: Punch in on the Dashboard page entry; set it as the initial page (home). Return to full screen.]

Make Dashboard the initial page — the first screen the app opens on. App opening on a blank Products screen later? Check this setting first. And rename any page differing from mine by a space or capital: page names become the addresses our buttons point to.

Pause here — your screen should now show eight pages, Dashboard set as home.

[PAUSE]

## Chapter 4 — Data types & app state (3:42)

**Skill for this chapter:** data types and app state — teaching the app what a product is, and giving it a memory.

[SCREEN: Full workspace. Left rail: open Data Types. Punch in on "Add Data Type". Click it.]

What: three data types — Product, Sale, Debtor. A data type is a template, like the printed stock card every new item gets: same boxes, every time. Without templates, every screen invents its own product, and they disagree.

[SCREEN: Create Product. Add fields one by one, punching in on each field name and type selector.]

Product first. Fields — one box each: name, String, text. costPrice, sellPrice, Double: decimals. stockQty, soldQty, Integer: whole numbers — you cannot stock half a bottle. category, String. Swap the types and values refuse to fit, then complain later in confusing places.

[SCREEN: Create Sale, then Debtor. Punch in on each completed field list.]

Sale: productName, category, quantity, total, profit, payment, customer, createdAt — the moment of sale; history filters need it. Debtor: customer, productName, category, quantity, amount, profit, productIndex, createdAt. productIndex remembers which product was taken, by position, so settling finds it exactly.

[SCREEN: Left rail: open App State. Full-workspace orientation shot. Punch in on "Add App State Variable".]

App state — the app's memory, the shopkeeper's mind during the day. Page state, met later, is one screen's short-term notes. Add three lists — many items in order, a row of bottles: products, sales, debtors. Offered a single Product? Fix the type now; one slot holds one bottle, we need the shelf.

[SCREEN: Add totals one by one, punching in on each default: todaySalesTotal, todayProfitTotal, weekSalesTotal, weekProfitTotal, totalOutstanding, bestSellerName, bestSellerQty, five cat totals.]

Then totals, each at zero: today and week sales and profit, totalOutstanding — Doubles. bestSellerName, empty; bestSellerQty, zero. Five category totals. These are the dashboard's numbers; Chapter 14 shows what happens when one is forgotten.

[SCREEN: Set initial value of products. Add six seeded products field by field; punch in on Cola 500ml complete.]

Seed six products — the shelves at opening. Noodles: zero eighty to one fifty, forty, Food. Cola: one to one seventy-five, twenty-four, Drinks. Milk Tin: two fifty to three fifty, twelve, Food. Detergent: six to nine, six, Household. Body Lotion: eight to twelve, three, Personal Care. Pain Relief: two to four, zero, Health — out of stock on purpose, so we watch zero handled honestly.

[SCREEN: Run Test Mode briefly: app opens on Dashboard page. Stop Test Mode. Return to full workspace.]

Mini test: run Test Mode. The app opens on Dashboard — blank, correct; we built memory, not screens. Opens elsewhere? Fix Chapter 3's initial-page setting, not this chapter's work.

Pause here — your screen should now show three data types and six stocked products, totals at zero.

[PAUSE]

## Chapter 5 — Products page (6:01)

**Skill for this chapter:** Generate Dynamic Children — one design builds a whole list — plus search and conditional colours.

[SCREEN: Full workspace. Pages panel: select ProductsPage. Orientation shot.]

What: the products list — the shelf display. Design one row; FlutterFlow repeats it per product. That is Generate Dynamic Children: one price card, copied for every bottle.

[SCREEN: Add Widget: TextField at top. Properties: Hint Text "Search products". Add page-state variable searchText. Punch in on the hint field and the page-state entry.]

Add Widget: a TextField, a box the user types into. Properties: Hint Text, Search products. Add page state searchText, empty. Page state is this screen's notebook; app state is the whole shop's memory. Search text belongs to this screen.

[SCREEN: Add Widget: ListView below search. Select ListView in Widget Tree. Properties: Generate Dynamic Children ON, source App State products. Punch in on the toggle and source picker.]

Below it, a ListView — a scrolling column for lists. In the Widget Tree, select it. Properties: Generate Dynamic Children ON; source App State, products. Fixed identical rows? The toggle is off, or the source wrong.

[SCREEN: Inside ListView add Container card. Properties: Padding 12, Border Radius 12. Inside: Row → Column (name, category), price text, stock text, status dot. Punch in on each Properties change.]

Design one card: a Container — a box that groups and styles — Padding twelve, Border Radius twelve. Inside: name over category, price, stock, status dot. One card, designed once.

[SCREEN: Bind name: select text → Properties → Text → Set from Variable → products item → name. Repeat: category, sellPrice (2 decimals, $ prefix), stockQty. Punch in on the variable picker each time.]

Bind the text: Set from Variable ties screen to data — the price tag tied to its shelf. Name, category, price (two decimals, dollar sign), stockQty. Every card reading "Product Name"? You typed fixed words — Chapter 14, trap one.

[SCREEN: Select status dot. Properties → Background Color → Conditional. Rules: stockQty == 0 red; stockQty <= threshold amber; else green. Punch in on each rule row.]

Status colours use a condition — a rule checked every time, like glancing at a shelf: plenty, low, gone. Dot, Background Color, Conditional. Zero: red. At or below its threshold: amber. Above: green. Zero first, or it matches amber and never shows red.

[SCREEN: TextField → Actions → On Text Change → Update Page State searchText. ListView filter: name contains searchText, both lowered. Punch in on the filter.]

Wire search. TextField, Actions: On Text Change, Update Page State searchText. ListView filter: name contains searchText. A filter shows the slice you asked for, deleting nothing. Lowercase both sides, or "cola" misses "Cola."

[SCREEN: Add Restock +10 button to card. Actions: On Tap → Update App State → products, Update Item at Index (this card's index) → stockQty + 10 → Show Snackbar "Restocked +10". Punch in on the index choice.]

Restock button, plus ten. Actions: On Tap, Update Item at Index — this card's own index, its position in the list, so it restocks its own product, not the first. stockQty plus ten. Snackbar: Restocked plus ten — the app saying "done."

[SCREEN: Test Mode: six cards with colours. Type "cola" → one card. Clear. Restock Pain Relief: 0 → 10, dot red → green. Stop Test Mode.]

Mini test. Six cards: Noodles one fifty, forty, green; Cola one seventy-five, twenty-four; Milk Tin three fifty, twelve; Detergent nine, six; Body Lotion twelve, three, amber; Pain Relief four, zero, red. Type cola: one card. Restock Pain Relief: zero to ten, red to green. Restart and the seeded six return.

Pause here — your screen should now show six cards, working search, and restock adding ten correctly.

[PAUSE]

## Chapter 6 — Product form (8:36)

**Skill for this chapter:** forms and validation — collecting input safely, refusing bad input politely.

[SCREEN: Full workspace. Pages panel: select ProductFormPage. Orientation shot. Add page parameter productIndex, Integer, default -1. Punch in on the parameter.]

What: the add-and-edit form — the printed stock card every new item gets. One form, two jobs, so it must know which: add a page parameter, a value handed to the page as it opens: productIndex, default minus one. Minus one: new. Zero or more: edit that position.

[SCREEN: Add TextFields: Name, Cost Price, Selling Price, Opening Stock, Low Stock Threshold. Punch in on Keyboard Type per field. Add Dropdown with five category options.]

Fields. Name: normal keyboard. Prices: Decimal keyboard, a number pad with a point. Opening Stock: Number. Low Stock Threshold: Number, pre-filled five. Category: a Dropdown — Food, Drinks, Household, Personal Care, Health. Fixed choices can never be misspelled; one lowercase "food" would split Chapter 11's Food total in two.

[SCREEN: Add page-state form variables. Punch in on initial values bound from products[productIndex] when editing.]

Page-state variables hold the typing. Editing pre-fills each field from the product, so you change one number, not everything. Edit form opening empty? The pre-fill binding is missing.

[SCREEN: Save button → Actions: Conditional Action (name empty OR costPrice <= 0 OR sellPrice <= 0 OR stockQty < 0) → Show Snackbar refusal. Punch in on the condition.]

Validation: checking input before saving — refusing a stock card with no price. Save, Actions: a Conditional Action first. name empty, OR a price zero or less, OR stock below zero: Show Snackbar — Please check: name is required and prices and stock must be zero or more. Stop.

[SCREEN: Save chain: branch add (index -1) vs update at index → Snackbar "Product saved" → Navigate Back. Punch in on Navigate Back.]

Validation passed, Save branches. Minus one: Add to App State products, soldQty zero. Otherwise: Update Item at Index. Snackbar: Product saved. Then Navigate Back — return to the screen you came from. Navigate To pushes a new screen on top; push here and users press Back eight times. Chapter 14 revisits that mistake.

[SCREEN: Delete button: Conditional Visibility productIndex >= 0. Actions: Show Dialog "Delete product?" / "This will permanently delete this product." / Delete / Cancel. Confirm branch: remove at index → Snackbar "Product deleted" → Navigate Back. Punch in on the dialog.]

Delete lives only in edit mode: Conditional Visibility — showing or hiding by rule — productIndex zero or more. Action: Show Dialog, a pop-up that blocks until answered. Title: Delete product? Message: This will permanently delete this product. Only Delete removes it. Cancel does nothing — exactly right. Destructive actions always ask first.

[SCREEN: Test Mode: Save empty → refusal. Add Test Soap 1.20/2.00/10 Personal Care → saved. Edit to 2.50. Delete → dialog → Cancel (survives) → Delete again → confirm → six remain. Stop Test Mode.]

Mini test — the exact one this build passed. Save empty: refused. Add Test Soap: one twenty, two dollars, ten. Product saved. Edit to two fifty. Delete: dialog asks. Cancel: it survives. Confirm: Product deleted; six remain.

Pause here — your screen should now show saving, refusal of bad input, pre-filled editing, and delete asking first.

[PAUSE]

## Chapter 7 — Record a sale (11:04)

**Skill for this chapter:** actions and calculations — where one tap becomes money, stock, and profit.

[SCREEN: Full workspace. Pages panel: select RecordSalePage. Orientation shot.]

What: the record-sale screen — the heart of the app, the till. Product, quantity, payment, done. No typing prices, no mental arithmetic. Everything mistypeable, this screen calculates or constrains.

[SCREEN: Product picker ListView (Generate Dynamic Children from products). Row tap → Update Page State selectedIndex. Page state: selectedIndex, quantity=1, payment="Cash", customerName. Punch in on selected-row styling.]

The picker: a ListView from products — Chapter 5's skill, reused. Rows: name, price, stock. Tapping sets selectedIndex; the row highlights. Page state: quantity one, payment Cash, customerName empty.

[SCREEN: Stepper: minus IconButton (conditional quantity > 1), quantity text bound, plus IconButton. Live total: quantity × sellPrice, 2 decimals. Punch in on the total changing.]

Quantity stepper: minus, number, plus — guarded at one; selling zero items is not a sale. The live total: quantity times sellPrice. Three Colas: five twenty-five, updating before your eyes.

[SCREEN: Payment chips Cash/Transfer/POS set payment. "Sell on credit" switch sets isCredit; customer TextField: Conditional Visibility isCredit == true. Punch in on the switch and the visibility condition.]

Payment: three chips — Cash, Transfer, POS. Below them, a switch: Sell on credit. Turn it on, and a customer name field appears. Cash needs no name; credit is meaningless without one. Field showing for Cash? Your condition is inverted.

[SCREEN: Complete Sale → Actions: Conditional Action guard quantity > stockQty → Show Snackbar "Not enough stock — only [stockQty] available". Punch in on the bound number in the message.]

The guard: a check stopping a bad action before it happens — "we only have three," before money moves. Complete Sale, first action: quantity greater than stockQty? Show Snackbar: Not enough stock — only, the stock number bound in, available. Stop. Five Body Lotions against three: refused, everything untouched.

[SCREEN: Cash/Transfer/POS chain with punch-ins per action: 1 Add Sale. 2 Update product stockQty−qty, soldQty+qty. 3–6 today/week totals. 7 five category conditionals. 8 best-seller conditional. 9 Snackbar "Sale recorded". 10 Navigate Back.]

Cash, Transfer and POS branch — the action chain: instructions in order, and order is everything. One: Add to sales — total equals quantity times sellPrice; profit equals sellPrice minus costPrice, times quantity. Cola: seventy-five cents margin; three Colas, profit two twenty-five. Two: update the product at selectedIndex — stockQty minus quantity, soldQty plus quantity. Three to six: today and week, sales and profit. Seven: five category conditionals; one fires. Eight: if soldQty beats bestSellerQty, set the best seller. Nine: Sale recorded. Ten: Navigate Back. Forget action eight and Chapter 14's stale best seller appears.

[SCREEN: Credit branch: condition isCredit switch on and customerName not empty → Add Debtor (customer, productName, category, quantity, amount=total, profit, productIndex, createdAt) → update product stock/soldQty → Snackbar "Saved to credit book" → Navigate Back. Punch in on Debtor fields.]

Credit branch — a different road. Guard the name: credit without one is a gift. Add to debtors: customer, product, quantity, amount equals total, profit, productIndex equals selectedIndex, createdAt now. Update the product's stock and sold count — goods left the shelf. But no money totals move; those wait for payment day, Chapter 12. Snackbar: Saved to credit book. Goods moving and money moving are different events.

[SCREEN: Test Mode: Cola ×3 Cash → Sale recorded; Products Cola 21. Body Lotion ×5 → refusal, stock 3. Milk Tin ×2 Transfer. Stop Test Mode.]

Mini test. Three Colas, Cash: Sale recorded; Cola twenty-four to twenty-one. Five Body Lotions: refused. Two Milk Tins, Transfer: seven dollars. Totals: twelve twenty-five, four twenty-five. Stock not dropping? Action two used the wrong index; use selectedIndex.

Pause here — your screen should now show sales completing, oversells refused, and credit routing to the book.

[PAUSE]

## Chapter 8 — Dashboard (13:54)

**Skill for this chapter:** binding a home screen to live totals — one glance answers the three night-time questions.

[SCREEN: Full workspace. Pages panel: select DashboardPage. Orientation shot.]

What: the dashboard — the notebook's replacement. Three questions, three numbers: today's sales, today's profit, outstanding credit. Plus a warning and one big button. Everything bound, nothing typed; the numbers move the instant a sale lands.

[SCREEN: Three stat cards. Bind values: todaySalesTotal, todayProfitTotal, totalOutstanding; format $#,##0.00. Punch in on the format setting.]

Three cards: Today's Sales, Today's Profit, Outstanding Credit — bound to todaySalesTotal, todayProfitTotal, totalOutstanding, two decimals, dollar sign. A card showing zero after a sale? You bound a page-state copy. Bind directly to App State, always.

[SCREEN: Low-stock count: bind filtered count (stockQty <= threshold). Conditional text colour: count > 0 orange #d97706, count == 0 dark #111827. Punch in on the conditional colour.]

The warning: a count of products at or below threshold — a filtered count, search's idea reused. Above zero, orange; zero, calm dark. Orange pulls the eye; dark at zero says all is well without shouting. Before the first sale, Recent Sales shows: No sales yet today.

[SCREEN: Record Sale button large. Actions: Navigate To RecordSalePage; Allow Back Navigation ON; Replace Route OFF. Punch in on both toggles.]

Record Sale button: large, one tap away. Navigate To RecordSalePage. Allow Back Navigation ON — the sale screen gets a back button. Replace Route OFF — the dashboard stays underneath. Every navigation button here uses those settings.

[SCREEN: Recent Sales ListView: Generate Dynamic Children from sales, reversed, limit 5. Row: name, Qty · payment, amount. Punch in on reverse/limit settings.]

Recent Sales: Generate Dynamic Children from sales, reversed — newest first, like the top receipt on a spike — limited to five. Rows: name, quantity, payment, amount.

[SCREEN: Nav buttons: Products, History, Low Stock, Profit, Debtors — Navigate To, back ON, replace OFF. Then each page's AppBar: Show Default Button ON. Punch in on one AppBar toggle.]

Navigation: Products, History, Low Stock, Profit, Credit Book — Navigate To each, back on, replace off. Then every AppBar, a screen's top bar: Show Default Button ON — that toggle is the back button. We skipped five pages; Stage 6 caught every one.

[SCREEN: Test Mode: fresh Dashboard $0.00/$0.00, low stock 2 orange, No sales yet today. Cola ×3 Cash → $5.25/$2.25, recent sale on top. Products → back in one press. Stop Test Mode.]

Mini test. Fresh: zeros, low stock two in orange, No sales yet today. Sell three Colas: five twenty-five, two twenty-five, Cola atop Recent Sales. Tap Products, then back: one press home. Two presses means a Replace Route toggle is wrong.

Pause here — your screen should now show live dashboard numbers and every section one tap away, one press back.

[PAUSE]

## Chapter 9 — Sales history (15:58)

**Skill for this chapter:** filtering — showing the right slice of the same data.

[SCREEN: Full workspace. Pages panel: select SalesHistoryPage. AppBar Show Default Button ON. Orientation shot.]

What: sales history — the receipt spike, searchable by period. The shopkeeper must answer "what did I sell?" for any period, and fix mistakes. Every Sale carries its createdAt time from Chapter 4; this page is where that field earns its keep.

[SCREEN: Filter chips Today / This Week / All; page state selectedFilter. Punch in on selected-chip styling.]

Three chips: Today, This Week, All. Page state selectedFilter remembers the choice. A filter deletes nothing; it shows the slice you asked for — pulling today's receipts off the spike while the rest stay spiked.

[SCREEN: ListView Generate Dynamic Children from sales reversed. Filter condition on createdAt vs selectedFilter. Row: name, Qty · payment · $amount, date/time. Punch in on the date condition.]

The list: Generate Dynamic Children from sales, reversed. The filter compares each createdAt: Today keeps today's date; This Week, seven days; All, everything. Rows show product, quantity, payment, amount, time. Dates are the fiddliest beginner topic: build one filter, test it, copy the pattern. Today showing yesterday's sale? Compare dates, not raw timestamps.

[SCREEN: Delete icon per row. Chain: remove sale at index → product stockQty +qty, soldQty −qty → subtract today/week/category totals → Snackbar "Sale deleted, stock restored". Punch in on each subtraction.]

The repair tool: a delete icon per row, reversing the sale exactly. Remove the sale at its index. Its product: stockQty plus quantity, soldQty minus quantity. Subtract total and profit from today and week; subtract total from its category. Then: Sale deleted, stock restored. Reverse every sibling the sale touched — miss one subtraction and totals drift by exactly one sale, forever.

[SCREEN: Test Mode: three sales listed newest-first summing $21.25. Switch Week/All. Delete Milk Tin entry → stock 10→12, Dashboard $14.25/$5.25. Stop Test Mode.]

Mini test, our running session. Today: Detergent Credit Paid nine, Milk Tin Transfer seven, Cola Cash five twenty-five — summing to twenty-one twenty-five, the dashboard's number. Delete the Milk Tin entry: Sale deleted, stock restored; Milk Tin ten back to twelve; dashboard fourteen twenty-five, five twenty-five. Entries and dashboard agree to the cent — that agreement is the test.

Pause here — your screen should now show period filtering and deletions restoring stock and totals.

[PAUSE]

## Chapter 10 — Low stock (17:56)

**Skill for this chapter:** conditional lists — a page that builds itself from a rule.

[SCREEN: Full workspace. Pages panel: select LowStockPage. AppBar Show Default Button ON. Orientation shot.]

What: the low-stock page. Memory fails — the shopkeeper discovers the empty shelf when the customer does. This page discovers it first. A conditional list builds itself from a rule: products at or below their threshold, five by default. Sell down to five, a product joins by itself; restock above, it leaves.

[SCREEN: Header: combined text "Products needing restock: " + filtered count. Punch in on the binding.]

Header: Products needing restock, count bound in — combined text, words plus a live number. The wording reads correctly at every count, including one. Choose phrasing that survives every count.

[SCREEN: ListView Generate Dynamic Children from products filtered stockQty <= threshold. Row: name, Stock qty, status dot, Restock +10 (same update action). Punch in on the filter.]

The list: Generate Dynamic Children from products, filtered where stockQty is at or below threshold. Rows: name, stock, status dot, and a Restock shortcut — the same plus-ten action, placed where the warning is. Warning, action, resolution, one screen. Build the action once; point both buttons at it.

[SCREEN: Empty-state text "All products are well stocked." Conditional Visibility: filtered count == 0. Punch in on the condition.]

Empty state: count zero shows — All products are well stocked. An empty page with no words looks broken; with kind words, finished. Say what is true, plainly.

[SCREEN: Test Mode: after Detergent credit sale, list shows 3 (Detergent 5, Body Lotion 3, Pain Relief 0). Restock each +10 → list empties, Dashboard count 0 dark. Stop Test Mode.]

Mini test. After the Detergent credit sale, Detergent falls six to five — at threshold, so it joins. Three named: Detergent five, Body Lotion three, Pain Relief zero. Header three; dashboard three, orange. Restock each: fifteen, thirteen, ten. The list empties; dashboard zero, calm dark. A restocked product lingering? Your filter compares a fixed five instead of the product's threshold, or restock hit the wrong index. Check the index first; it is almost always the index.

Pause here — your screen should now show only low products, counted, clearing as you restock.

[PAUSE]

## Chapter 11 — Profit view (19:46)

**Skill for this chapter:** presenting calculated data — numbers turned into decisions, no chart library needed.

[SCREEN: Full workspace. Pages panel: select ProfitPage. AppBar Show Default Button ON. Orientation shot.]

What: the profit view. Sales say money moved; profit says money earned — a busy shop versus a profitable one. This page turns Chapter 7's calculations into decisions: what to stock deeper, which category carries the shop.

[SCREEN: Bind Profit Today/Week (#,##0.00, $). Best-seller block: visibility bestSellerQty > 0 → name + units; else "No sales yet". Punch in on the visibility condition.]

Bind Profit Today and This Week. Best-Selling Product: bestSellerQty above zero shows name and units — Cola, three units sold. At zero: No sales yet. Conditional Visibility swaps the two. Promotion needs strictly greater; a tie keeps the earlier leader.

[SCREEN: Build one bar: track Container 300×14 #E5E7EB radius 7; Child Alignment centre-left (X −1, Y 0). Fill Container teal #39D2C0, width = total × 15 capped 300. Punch in on Child Alignment.]

Sales by category — five bars, no chart library. A bar is a number wearing a shape. Build one; copy it four times. Track: three hundred wide, fourteen high, light grey, corners seven. Critical: Child Alignment centre-left, X minus one — it pins the fill left, free to be narrower. Skip it and every fill screams full at zero dollars. We shipped that bug; Chapter 14 revisits it. Fill: teal, width equals category total times fifteen, capped at three hundred. Household nine: one hundred thirty-five.

[SCREEN: Duplicate bar ×5; bind each fill + $ total to its cat*Total. Empty state "No category sales yet" visible when all five == 0. Punch in on one binding.]

Duplicate four times; bind each fill and total to its own category. One wrong binding and two categories mirror each other forever. Check each by name. All five zero: No category sales yet.

[SCREEN: Test Mode: after cash+transfer+credit-paid: Profit $7.25/$7.25, Cola 3 units, Food $7.00, Drinks $5.25, Household $9.00, empty tracks grey. After Milk Tin deletion: $5.25, Food $0.00. Stop Test Mode.]

Mini test. After cash, transfer, and settled credit: Profit seven twenty-five; Cola best seller; Food seven, Drinks five twenty-five, Household nine; Personal Care and Health zero, tracks grey. Delete the Milk Tin sale: profit five twenty-five, Food zero, bar drained. The page followed every event untouched.

Pause here — your screen should now show profit, a best seller, and five live bars.

[PAUSE]

## Chapter 12 — Credit book (21:40)

**Skill for this chapter:** multi-step actions — one tap settling a debt across the whole app.

[SCREEN: Full workspace. Pages panel: select DebtorsPage. AppBar title "Credit Book", Show Default Button ON. Orientation shot.]

What: the credit book. "I will pay tomorrow" is real shop life; forgotten credit is lost money. Paper forgets. This page remembers: who, what, how much, since when.

[SCREEN: Header bound "Total Outstanding Credit: $" + totalOutstanding. ListView Generate Dynamic Children from debtors. Row: customer, "Owes: $amount", product × qty, date. Punch in on header binding.]

Header: Total Outstanding Credit, bound to totalOutstanding — the dashboard's number, from the same memory, so the screens never disagree. List: Generate Dynamic Children from debtors. Rows: customer, Owes with the amount, goods taken, date — everything needed to ask for money politely and precisely.

[SCREEN: Empty-state "No one owes you money right now." Visibility: debtors length == 0. Mark as Paid button per row. Punch in on the condition.]

Empty state: debtors length zero shows — No one owes you money right now. Never leave a blank. Each row carries Mark as Paid — now the most careful chain in the app.

[SCREEN: Mark as Paid chain with punch-ins: 1 Add Sale (Credit Paid). 2–5 today/week totals. 6 totalOutstanding − amount. 7 category conditionals. 8 best-seller check via products[productIndex].soldQty (no soldQty change). 9 Remove debtor at index. 10 Snackbar "Marked as paid".]

Mark as Paid — ten actions, in order. One: Add to sales from the debtor — total equals amount owed, profit carried over, payment Credit Paid, createdAt now. Two to five: today and week, sales and profit. Six: totalOutstanding minus the amount. Seven: the five category conditionals; one fires. Eight: best-seller re-check via productIndex — never add to soldQty again; units were counted on credit day. Nine: remove the debtor at this row's index. Ten: Marked as paid. Stock never drops here; it dropped when goods left.

[SCREEN: Test Mode: Detergent credit Amina $9.00 → book row, outstanding $9.00, Dashboard sales unchanged $12.25/$4.25. Mark as Paid → book empty, Dashboard $21.25/$7.25, History top Credit Paid, Detergent stock still 5. Stop Test Mode.]

Mini test. Detergent on credit for Amina, nine dollars. Book: Amina owes nine. Outstanding nine; dashboard sales unchanged — no money has arrived. Amina pays. Mark as Paid: book empties; dashboard twenty-one twenty-five, seven twenty-five; History top Detergent, Credit Paid, nine; Household nine. Detergent stock: still five — it fell on credit day. Stock falling twice? Your chain touches stock; remove that action. Outstanding stuck? Action six is missing.

Pause here — your screen should now show credit settled, totals correct, the book empty.

[PAUSE]

## Chapter 13 — Final full test run (23:41)

**Skill for this chapter:** Test Mode verification — proving the whole app with real numbers.

[SCREEN: Full workspace. Punch in on the Test Mode button in the toolbar. Launch a fresh Test Mode session.]

What: the full test. Building is half the job; proving is the other half. Test Mode runs the app as a user meets it. Eight flows, one fresh session, every number predicted before we tap. A test you predict is proof. Fresh: six seeded products, totals zero, No sales yet today, low stock two.

[SCREEN: F1 — Products: search "cola"; empty-form Save refusal; add Test Soap; edit price; restock +10; delete with dialog. Punch in on each result.]

Flow one, products. Search cola: one result. Save empty: refused. Add Test Soap: one twenty, two dollars, ten. Product saved. Edit to two fifty. Restock: twenty. Delete: dialog asks; confirm; Product deleted. Six remain. Flow one passes.

[SCREEN: F2 — Cola ×3 Cash. Dashboard $5.25/$2.25. Products: Cola 21. Punch in on each.]

Flow two, cash. Three Colas: five twenty-five. Dashboard: five twenty-five, two twenty-five. Stock twenty-four to twenty-one. Flow two passes.

[SCREEN: F3 — Body Lotion ×5 attempt → refusal. Stock still 3. Punch in on the message.]

Flow three, the guard. Five Body Lotions against three: refused — only three available. Stock still three; totals unmoved. Flow three passes.

[SCREEN: F4 — Milk Tin ×2 Transfer. Dashboard $12.25/$4.25. History entry with time. Punch in on totals.]

Flow four, transfer. Two Milk Tins: seven dollars. Dashboard: twelve twenty-five, four twenty-five. History shows the entry with its time. Stock twelve to ten. Flow four passes.

[SCREEN: F5 — Detergent ×1 Credit for Amina. Credit Book row; Dashboard outstanding $9.00, sales unchanged. Punch in on both.]

Flow five, credit. Detergent, nine dollars, for Amina. Saved to credit book. Outstanding nine; sales unchanged. Detergent six to five; low stock three. The book: Amina owes nine. Flow five passes.

[SCREEN: F6 — Mark as Paid. Dashboard $21.25/$7.25. Profit: Cola 3 units, Household $9.00, Food $7.00, Drinks $5.25. Punch in on each.]

Flow six, settle. Mark as Paid. Amina leaves the book; outstanding zero. Dashboard: twenty-one twenty-five, seven twenty-five. Profit: Cola best seller; Household nine, Food seven, Drinks five twenty-five. Flow six passes.

[SCREEN: F7 — History filters Today/Week/All; delete Milk Tin entry → stock 12, Dashboard $14.25/$5.25. Punch in on stock before/after.]

Flow seven, history. Today: three entries summing to twenty-one twenty-five. Delete the Milk Tin entry: Sale deleted, stock restored; Milk Tin ten back to twelve; dashboard fourteen twenty-five, five twenty-five. Flow seven passes.

[SCREEN: F8 — Low Stock: 3 listed; restock each +10; count 0 dark. Profit final: $5.25, Food $0.00, Drinks $5.25, Household $9.00. Final Dashboard. Punch in on each.]

Flow eight, warnings and truth. Low Stock: three — Detergent five, Body Lotion three, Pain Relief zero. Restock each: fifteen, thirteen, ten. List empties; count zero, calm dark. Profit final: five twenty-five; Food zero — the deleted Milk Tin took its seven — Drinks five twenty-five, Household nine. Final dashboard: fourteen twenty-five, five twenty-five, low stock zero, outstanding zero. Eight flows, every number exact. That is what done means.

Pause here — your screen should now show a working shop, all agreeing to the cent.

[PAUSE]

## Chapter 14 — Mistakes beginners make (26:18)

**Skill for this chapter:** debugging habits — meeting seven traps while they are cheap.

[SCREEN: Show each trap briefly as named: unbound text, full-width bar at zero, stranded page, stale best seller, instant delete, stacked pages, orange zero. Full workspace between each.]

Seven traps catch almost every beginner — every one appeared in this build. For each: what it looks like, why, the fix.

Trap one: typed text instead of binding — every card reading Product Name. Why: fixed words, not data. Fix: Set from Variable. Words are decoration; binding is information.

Trap two: a bar full-width at zero. Why: the track stretches its child; Child Alignment was never set. Fix: centre-left, X minus one — then zero looks like zero.

Trap three: missing back buttons. Looks like: a page you cannot leave. Why: Show Default Button ships off, and nobody warns you. Fix: turn it on everywhere, then test the trip home from each page. We found five pages stranded this way.

Trap four: the stale best seller. Looks like: profit right, best seller wrong. Why: a sale touches six things — stock, sold count, today, week, category, best seller — and one was skipped. Fix: the checklist. Name every update; find the missing one.

Trap five: deleting without asking — one tap, product gone. Why: delete fired directly. Fix: Show Dialog first, removal only on confirm. Destructive actions always ask.

Trap six: page stacking — eight Back presses through ghost copies. Why: Save used Navigate To each time. Fix: Navigate Back for finishing actions. Go back to the screen that waits.

Trap seven: the warning that cries wolf — orange at zero. Why: the colour was fixed, not conditional. Fix: orange only above zero, calm dark at zero. A warning that never rests teaches users to ignore warnings.

[PAUSE]

Test the refusals, not only the happy path: the oversell, the empty form, the cancelled delete. Apps earn trust at their edges. Predict, tap, compare — that loop is the whole craft of testing, and you have now done it eight times.

## Chapter 15 — Skills recap + next project (28:28)

**Skill for this chapter:** consolidation — naming what you now know, so it stays yours.

[SCREEN: Dashboard in Test Mode. Slow final tour of every page. Chris's avatar visible.]

Look at what you built: a shop that knows its sales, profit, stock, and debts. No code. Your skills: widgets; Properties; pages and working back buttons; data types; app state and lists; Generate Dynamic Children; binding; forms and validation; actions and chains; conditions, guards, conditional colours; calculations; search and filters; empty states; dialogs that ask before destroying; Test Mode proof — predict, tap, compare. That is the core of app building.

[SCREEN: Punch in on the seeded products, then return to full screen.]

One honest boundary: this project keeps data in app state — the shop's memory for the session. Restart, and the seeded six return, totals at zero. Deliberate: master state first. A real database, remembering across restarts, is its own lesson, built directly on everything you just did. Nothing here is thrown away.

[SCREEN: End card, Skillzversity, dashboard numbers behind.]

One sale... and you already know today's profit. Subscribe for Project 2 — it builds on these exact skills. Build the shop. Then build the next thing.

[PAUSE]

---

## Production notes (not narrated)

- v2 direction (Chris, 2026-12-17): super detailed and clear, no matter the length. Detail and clarity win over runtime; the v1 "fifteen minutes" hook claim was replaced with "In this video," so no duration is promised.
- Narration voice: pending Chris's choice (Sample B narrator, his own recorded narration, or another voice). Chris has not authorized a cloned voice for tutorials; do not present clone narration as the plan. Script lines are short and declarative at 130–140 wpm with pauses after new concepts, suiting any candidate voice.
- Demo numbers: Chapter 1 hook uses the standalone 2-Colas demo ($3.50, stock 24 → 22). Mini tests and Chapter 13 mirror the verified Stage 6 session exactly: F1 Test Soap ($1.20/$2.00/10 → edit $2.50 → restock 20 → delete with dialog); F2 Cola ×3 cash $5.25 (profit $2.25, stock 24→21); F3 oversell Body Lotion ×5 refused ("Not enough stock — only 3 available"); F4 Milk Tin ×2 transfer $7.00 ($12.25/$4.25, stock 12→10); F5 Detergent credit $9.00 for Amina (outstanding $9.00, sales unchanged, Detergent 6→5, low stock 3); F6 Mark as Paid ($21.25/$7.25, Household $9.00, Food $7.00, Drinks $5.25, best seller Cola 3 units); F7 delete Milk Tin entry (stock 10→12, $14.25/$5.25); F8 Low Stock 3 (Detergent 5, Body Lotion 3, Pain Relief Pack 0) restocked +10 each → count 0 dark; final Profit $5.25 (Food $0.00, Drinks $5.25, Household $9.00).
- Build facts taught: bar track 300×14 #E5E7EB radius 7, fill #39D2C0, width = total × 15 capped at 300, Child Alignment centre-left (X −1); low-stock conditional colour orange #d97706 above 0, dark #111827 at 0; validation message "Please check: name is required and prices/stock must be 0 or more."; delete dialog "Delete product?" / "This will permanently delete this product."; Low Stock header "Products needing restock: [count]"; empty states "No sales yet today", "All products are well stocked.", "No one owes you money right now.", "No category sales yet", "No sales yet" (best seller); snackbars "Product saved", "Product deleted", "Restocked +10", "Sale recorded", "Saved to credit book", "Marked as paid", "Sale deleted, stock restored".
- Chapter 14 traps are the real defects from this build: Stage 5 (bar alignment, Profit/Debtors back buttons, best-seller sibling update) and Stage 6 D1–D4 (delete confirmation, Navigate Back stacking, restock wording, low-stock colour at 0), plus typed-text binding from Stage 2 verification.
- FlutterFlow AI tools: none used in Stages 2–6; the script teaches the fully manual path, as built, and says so once in Chapter 2.
- Deliberately not scripted: online payments/POS, accounts, cloud sync (Firebase), barcode scanning, printed receipts, chart libraries. Project 1 keeps data in app state; the script states plainly (Ch 15) that restarting resets to the seeded six — persistence is a later lesson.
- Word counts in the chapter table are verified narration-only counts (script-counted 2026-12-17).
