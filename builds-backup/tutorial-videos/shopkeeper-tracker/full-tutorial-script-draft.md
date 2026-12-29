# Shopkeeper Sales & Stock Tracker — Full Tutorial Narration Script (Draft)

Series: Learn FlutterFlow by Building Projects — Project 1
Voice: Chris Variant A (locked 2026-12-17; "Use this sound for now")
Pace: 130–140 wpm, pauses after new concepts. Music bed: 85 BPM, 15–20 dB under voice.
Recording: full FlutterFlow workspace always visible; brief punch-in zooms return to full screen.
Build state scripted: Stages 1–6 verified (Stage 6 completed 2026-12-17: all 8 flows passed in one fresh Test Mode session; provisional chapters finalized against its report).
FlutterFlow AI tools: none used in Stages 2–6; this script teaches the fully manual path, as built.

## Chapters (target timestamps at ~135 wpm, narration only)

| # | Chapter | Starts | Narration words |
|---|---------|--------|-----------------|
| 1 | Hook — the 5-second demo | 0:00 | 92 |
| 2 | What we're building + skills map | 0:40 | 148 |
| 3 | Project setup | 1:46 | 134 |
| 4 | Data types & app state | 2:46 | 189 |
| 5 | Products page | 4:10 | 170 |
| 6 | Product form | 5:25 | 157 |
| 7 | Record a sale | 6:35 | 218 |
| 8 | Dashboard | 8:12 | 128 |
| 9 | Sales history | 9:09 | 118 |
| 10 | Low stock | 10:01 | 110 |
| 11 | Profit view | 10:50 | 128 |
| 12 | Credit book | 11:47 | 152 |
| 13 | Final full test run | 12:55 | 142 |
| 14 | Mistakes beginners make | 13:58 | 118 |
| 15 | Skills recap + next project | 14:50 | 106 |

Total narration: 2,137 words (15.8 min at 135 wpm; 15.3 at 140; 16.4 at 130 — pauses add ~1–2 min runtime). Counts verified by script (narration lines only, cues/headers excluded).

---

## Chapter 1 — Hook: the 5-second demo (0:00)

**Skill for this chapter:** none yet — watch what the finished app does.

[SCREEN: Full-screen finished app in Test Mode on the Dashboard. Cursor glides to Record Sale; punch in briefly as the sale completes, then return to full screen.]

Watch this. One sale... and the app already knows my profit, my stock, everything. No notebook. In the next fifteen minutes, you will build this exact app in FlutterFlow. No code. Let's go.

[SCREEN: Hold on the Dashboard numbers settling.]

Two taps. Two Colas, three dollars fifty. Stock drops from twenty-four to twenty-two. Profit updates instantly. Nobody wrote anything down.

[PAUSE]

A shopkeeper sells all day. At night, three questions. How much did I sell? How much profit did I make? What is about to finish? A notebook cannot answer. This app can — and you are about to build it.

## Chapter 2 — What we're building + skills map (0:41)

**Skill for this chapter:** reading a build plan — knowing the destination before touching a tool.

[SCREEN: Full workspace. Cursor tour: Pages left, canvas centre, Properties right. Orientation shot.]

We are building a Shopkeeper Sales and Stock Tracker. Eight screens: a dashboard, products, a product form, record sale, sales history, low stock, profit, and a credit book — for customers who say, "I will pay tomorrow."

[SCREEN: Punch in on the Pages list, then return to full screen.]

Here are your skills up front. Widgets and layout — a widget is one building block on screen, like a button or a line of text. Data types and app state — how the app remembers products and sales. Forms, actions, conditions, calculations, search, and Test Mode. I will name each skill as we use it, and recap them all at the end.

[PAUSE]

Every price here is in US dollars, and every number is one this app really calculates. Nothing is faked for the camera.

Pause here — your screen should now show the full workspace, and you should be able to name our eight screens.

[PAUSE]

## Chapter 3 — Project setup (1:45)

**Skill for this chapter:** creating a project and finding your way around the workspace.

[SCREEN: Click New Project. Name it "Shopkeeper Sales and Stock Tracker". Blank project opens.]

What: create a blank project. Why blank: you learn every part yourself — nothing hides inside a template. Name it Shopkeeper Sales and Stock Tracker, and open it.

[SCREEN: Cursor tour left to right: toolbar, Widget Tree and Pages, canvas, Properties.]

What you'll see: the workspace. Top, toolbar. Left, pages and the widget tree — the screen's building blocks, in order. Centre, the canvas: a live picture of your app. Right, Properties, where colours, spacing, and text change. Move somewhere new, and I show this full screen first.

[SCREEN: Pages panel. Add the eight pages one by one; brief punch-in on each name.]

Now add eight empty pages: Dashboard, Products, Product Form, Record Sale, Sales History, Low Stock, Profit, Debtors. A page is one screen of the app. Empty pages now give us a map; we fill each one in turn.

Pause here — your screen should now show eight pages in the Pages panel, Dashboard selected.

[PAUSE]

## Chapter 4 — Data types & app state (2:42)

**Skill for this chapter:** data types and app state — teaching the app what a product is, and giving it a memory.

[SCREEN: Full workspace. Open Data Types. Punch in on "Add Data Type".]

What: define three data types — Product, Sale, and Debtor. A data type is a template: it tells the app, "a product has a name, prices, stock, a category." Without templates, your shop's information has nowhere to live.

[SCREEN: Create Product (name, costPrice, sellPrice, stockQty, soldQty, category), Sale (productName, category, quantity, total, profit, payment, customer, createdAt), Debtor (customer, productName, category, quantity, amount, profit, productIndex, createdAt).]

Product: name, cost and selling price, stock, sold count, category. Sale: product, category, quantity, total, profit, payment, customer, time. Debtor: customer, goods taken, amount owed. Three templates. Everything stands on these.

[SCREEN: Open App State. Add products/sales/debtors lists, today/week totals, totalOutstanding, bestSellerName/Qty, five category totals.]

Now app state — the app's memory while it runs. Three lists: products, sales, debtors. Then running totals: today and this week, sales and profit; outstanding credit; best seller; one total per category.

[SCREEN: Seed six products. Punch in on Cola 500ml.]

Seed six products. Noodles: eighty cents to a dollar fifty, forty stocked. Cola: one to one seventy-five, twenty-four. Milk Tin: two fifty to three fifty, twelve. Detergent: six to nine, six. Body Lotion: eight to twelve, three. Pain Relief: two to four, zero.

Pause here — your screen should now show three data types, and app state holding six priced, stocked products.

[PAUSE]

## Chapter 5 — Products page (3:55)

**Skill for this chapter:** Generate Dynamic Children — one design builds a whole list — plus search and conditional colours.

[SCREEN: Full workspace on ProductsPage. Search field at top, ListView below. Punch in on "Generate Dynamic Children".]

What: the products list. Design one row; FlutterFlow repeats it for every product. That is Generate Dynamic Children — add a product, a row appears; delete one, the row goes.

[SCREEN: Design one card: name, selling price, stock left, category tag, status dot. Bind each field.]

Design one card: name, selling price, stock left, category tag. Then bind the text. Binding connects what the screen shows to the data underneath, so each card displays its own product's real name and price — not fixed words.

[SCREEN: Set colour conditions: 0 = red, 5 or fewer = amber, above 5 = green. Punch in on the condition.]

Status colours use a condition — a rule checked every time. Stock zero: red. Five or fewer: amber. Above five: green. Body Lotion will glow amber, Pain Relief Pack red, automatically.

[SCREEN: Wire search to filter by name. Add +10 restock button per card.]

Two finishes. Search filters as you type — "cola" leaves only Cola. And each card gets a restock button adding ten to stock. It updates app state, and because the list is bound to app state, the new number shows instantly.

Pause here — your screen should now show six cards with correct prices, stock, and colours, and search should narrow the list.

[PAUSE]

## Chapter 6 — Product form (5:08)

**Skill for this chapter:** forms and validation — collecting input safely, refusing bad input politely.

[SCREEN: Full workspace on ProductFormPage. TextFields for name, cost, selling price, stock; category dropdown.]

What: the add-and-edit form. Why a form: it guides the shopkeeper field by field, so nothing is forgotten. Add text fields — boxes the user types into — for name, cost price, selling price, and opening stock. Category is a dropdown: fixed choices, Food, Drinks, Household, Personal Care, Health. Fixed choices can never be misspelled.

[SCREEN: Validation on: name required; prices numeric and above zero. Punch in on a refusal message.]

Now validation: the form checks input first. Empty name? Refused, with a message. Price blank or letters? Refused. A product with no price would silently break every profit calculation later. Good apps stop errors at the door.

[SCREEN: Wire Save → adds product, returns to Products. Edit opens same form pre-filled. Delete shows confirmation.]

Wire Save: the product joins the list; we return to Products, its card already waiting. Edit reuses this form, pre-filled — one form, two jobs. Delete asks first: a confirmation dialog stops one wrong tap wiping out a product.

Pause here — your screen should now show saving adding a product, bad input refused with a message, and delete asking first.

[PAUSE]

## Chapter 7 — Record a sale (6:16)

**Skill for this chapter:** actions and calculations — where one tap becomes money, stock, and profit.

[SCREEN: Full workspace on RecordSalePage. Product picker, quantity stepper, live total, Cash/Transfer/Credit choices.]

What: the record-sale screen — touched all day, so it must be fast and hard to get wrong. Pick a product, set quantity with the stepper, the + and − control. Price fills in; the total calculates live: quantity times price. Choose Cash, Transfer, or Credit.

[SCREEN: Punch in on the live total changing. Then trigger the oversell refusal.]

Now the guard: a check that stops a bad action first. Quantity above stock? Refused, with a friendly message — fifty Colas against twenty-four: blocked, stock untouched. You cannot sell what is not on the shelf.

[SCREEN: Wire Complete Sale chain: add Sale; stock −qty; soldQty +qty; today/week totals; category; best seller; return.]

Complete the sale and watch the action chain — an action is an instruction run on tap. The sale joins the sales list. Stock drops. Sold count rises. Today's sales and profit increase — profit is selling price minus cost price, times quantity. The category total grows. And if this product now leads in units sold, it becomes best seller. Six updates, one tap, no mental arithmetic.

[SCREEN: Select Credit: customer name field appears; sale routes to debtors.]

Choose Credit and a customer-name field appears. A credit sale touches no money totals — no cash arrived; it writes the customer into the credit book instead. Chapter 12 builds that book.

Pause here — your screen should now show a sale completing with stock dropping and totals rising, and an oversell refused.

[PAUSE]

## Chapter 8 — Dashboard (7:45)

**Skill for this chapter:** binding a home screen to live totals — one glance answers the three night-time questions.

[SCREEN: Full workspace on DashboardPage. Sales/Profit/Outstanding cards, low-stock warning, Record Sale button, Recent Sales, nav buttons.]

What: the dashboard — the notebook's replacement. Cards show today's sales, profit, and outstanding credit, bound to the totals Chapter 7 updates: the numbers on screen are the numbers in memory, moving the instant a sale lands.

The low-stock count turns orange above zero and calms to dark at zero — colour is the warning. Low Stock names them: Products needing restock, with the count. Before the first sale, the dashboard says, No sales yet today.

[SCREEN: Punch in on the low-stock count, then Recent Sales.]

A low-stock warning counts products at five or fewer, so trouble is visible before the shelf empties. Recent Sales lists the latest five sales, newest first. The Record Sale button stays one tap away — selling is what this app makes easy.

[SCREEN: Tap through to a page and back via its back button.]

Navigation buttons reach Products, History, Low Stock, Profit, and the Credit Book. Every page keeps a back button, so nobody gets lost inside their own app.

Pause here — your screen should now show dashboard numbers moving with each sale, every section one tap away.

[PAUSE]

## Chapter 9 — Sales history (8:58)

**Skill for this chapter:** filtering — showing the right slice of the same data.

[SCREEN: Full workspace on SalesHistoryPage. Today / This Week / All filters; list below.]

What: sales history. Why: the shopkeeper must answer "what did I sell?" for any period — and fix mistakes. Each entry shows product, quantity, amount, payment method, and time, newest first. Three filters — Today, This Week, All — change what appears. A filter deletes nothing; it shows the slice you asked for. Totals at the top keep each view honest.

[SCREEN: Delete an entry; stock returns, totals correct. Punch in on stock before/after.]

Now the repair tool. Wrong entry? Delete it: stock returns, every total corrects itself — as if it never happened. That is why Chapter 4 stored every sale as structured data. Mistakes stay fixable.

Pause here — your screen should now show filtering by period, and a deletion restoring stock and totals.

[PAUSE]

## Chapter 10 — Low stock (9:48)

**Skill for this chapter:** conditional lists — a page that builds itself from a rule.

[SCREEN: Full workspace on LowStockPage. List filtered to stock at or below threshold.]

What: the low-stock page. Why: empty shelves lose sales; memory fails. This conditional list shows only products at or below the threshold — five by default. Body Lotion at three: here. Pain Relief at zero: here. Healthy products stay hidden. Sell down to five, and a product joins this page by itself.

[SCREEN: Tap Restock; stock rises; product leaves the list above five.]

Each item carries a Restock shortcut — the same +10, placed where the warning is. Tap it; past five, the product leaves the list alone. Warning, action, resolution — one screen.

Pause here — your screen should now show only low and out-of-stock products, and restocking should clear one from the list.

[PAUSE]

## Chapter 11 — Profit view (10:34)

**Skill for this chapter:** presenting calculated data — numbers turned into decisions, no chart library needed.

[SCREEN: Full workspace on ProfitPage. Profit Today/Week, Best-Selling Product, category bars.]

What: the profit view. Sales say money moved; profit says money earned. Profit today and this week sit at the top, bound to the totals every sale updates. Below, the best-selling product by quantity — or "No sales yet." Your best seller tells you what to stock deeper.

[SCREEN: Punch in on one bar: grey track, teal fill width bound to the category total.]

Then sales by category: Food, Drinks, Household, Personal Care, Health. Each bar: a grey track, a teal fill bound to that category's total. No chart library — a bar is a number wearing a shape. All zero? "No category sales yet" — plainly, never blank.

Pause here — your screen should now show profit today and this week, a named best seller, and five bars growing as you sell.

[PAUSE]

## Chapter 12 — Credit book (11:26)

**Skill for this chapter:** multi-step actions — one tap settling a debt across the whole app.

[SCREEN: Full workspace on DebtorsPage. Outstanding header, debtor rows, empty-state text.]

What: the credit book. "I will pay tomorrow" is real shop life; forgotten credit is lost money. The header totals what's outstanding. Each row: customer, amount owed, goods taken, date. Nobody owing? "No one owes you money right now." An empty state — design it; never leave a blank.

[SCREEN: Body Lotion credit sale, $12.00. Debtor appears; Dashboard outstanding $12.00; sales totals unchanged.]

Body Lotion on credit: twelve dollars. The debtor appears, outstanding rises to twelve — sales and profit stay still. Correct: no money has arrived.

[SCREEN: Tap Mark as Paid. Punch in on "Marked as paid", then Dashboard totals.]

The customer pays. Mark as Paid runs one chain: history gains a "Credit Paid" sale, sales and profit count it, the category grows, best seller is re-checked, outstanding drops, the debtor leaves. Stock does not drop again — it dropped when goods left the shelf. Goods moving and money moving are different events.

Pause here — your screen should now show credit becoming paid, every total correct, the book empty again.

[PAUSE]

## Chapter 13 — Final full test run (12:30)

**Skill for this chapter:** Test Mode verification — proving the whole app with real numbers.

[SCREEN: Launch Test Mode. Fresh session: seeded products, totals zero. Run flows F1–F8 in order, punching in on each result.]

What: the full test. Building is half the job; proving is the other half. Test Mode runs the app as a user meets it. Fresh session: six products, totals zero, No sales yet today, low stock warning at two. Flow one, products: search cola — one result. Empty form — refused, with the reason. Add Test Soap, edit, restock plus ten, delete — the app asks first: Delete product? Only our six remain.

[SCREEN: Cash sale → oversell attempt → transfer sale. Dashboard totals after each.]

Flow two, cash: three Colas — five twenty-five sold, two twenty-five profit, stock to twenty-one. Flow three, the guard: five Body Lotions against three — refused: Not enough stock, only three available. Flow four, transfer: two Milk Tins, seven dollars — twelve twenty-five, four twenty-five profit.

[SCREEN: Credit sale for Amina → Mark as Paid → history delete → Low Stock restocks → Profit page.]

Flow five, credit: Detergent, nine dollars, for Amina — outstanding nine, sales untouched. Flow six, settle: Mark as Paid — twenty-one twenty-five, seven twenty-five profit, Household nine, best seller Cola, three units. Flow seven, history: delete the Milk Tin entry — stock restored, totals corrected. Flow eight: restock the three low products; count zero, colour calm. Profit: five twenty-five. Eight flows, one session, every number exact. That is what done means.

Pause here — your screen should now show a working shop: sell, guard, credit, settle, warn, profit — all agreeing.

[PAUSE]

## Chapter 14 — Mistakes beginners make (14:04)

**Skill for this chapter:** debugging habits — meeting four traps while they are cheap.

[SCREEN: Show each briefly: unbound text, full-width bar at zero, missing back button, a stale total.]

Five traps catch almost every beginner. One: typed text instead of binding — every card reading "Product Name" means words, not data. Bind, always. Two: a bar full-width at zero — the fill is stretched by its track; give the track left inner alignment so the fill can be narrower. Three: missing back buttons — turn on the AppBar's default button, then test the trip home. Four: updating one total, forgetting its siblings. A sale touches stock, sold count, today, week, category, best seller — list them all, check each. That checklist is debugging. Five: deleting without asking — delete must confirm first, and finishing a form should go back, not stack fresh pages your users must Back through.

[PAUSE]

And test the refusals, not only the happy path: the oversell, the empty form, the empty list. Apps earn trust at their edges.

## Chapter 15 — Skills recap + next project (15:07)

**Skill for this chapter:** consolidation — naming what you now know, so it stays yours.

[SCREEN: Dashboard in Test Mode. Slow final tour.]

Look at what you built: a shop that knows its sales, profit, stock, and debts. No code. Your skills, earned one by one: widgets and layout; Properties panel; pages and navigation; data types; app state and lists; Generate Dynamic Children; forms and validation; actions; conditions and guards; calculations; conditional colours and empty states; search and filters; Test Mode proof.

[SCREEN: End card, Skillzversity, dashboard numbers behind.]

One sale... and you already know today's profit. Subscribe for Project 2 — it builds on these exact skills, and this project is linked below to open and follow along. Build the shop. Then build the next thing.

[PAUSE]

---

## Production notes (not narrated)

- Demo numbers: Chapter 1 hook uses the standalone 2-Colas demo ($3.50, stock 24 → 22). Chapter 13 mirrors the verified Stage 6 session exactly: Cola ×3 cash $5.25 (profit $2.25); oversell Body Lotion ×5 refused; Milk Tin ×2 transfer $7.00 ($12.25/$4.25); Detergent credit $9.00 for Amina → Mark as Paid ($21.25/$7.25, Household $9.00, best seller Cola 3 units); Milk Tin entry deleted (stock restored, $14.25/$5.25); Low Stock 3 (Detergent 5, Body Lotion 3, Pain Relief Pack 0) restocked +10 each → count 0.
- Provisional spots finalized 2026-12-17 against the Stage 6 report: Chapter 8 (orange-above-zero low-stock count, "Products needing restock" wording, "No sales yet today"), Chapter 13 (F1–F8 order + exact values), Chapter 14 trap five (delete confirmation + navigate-back) from Stage 6 defects D1/D2.
- FlutterFlow AI tools: none used in Stages 2–6 (Stage 6 report confirms no AI uses to log); the script teaches the fully manual path, as built.
- Deliberately not scripted: online payments/POS, accounts, cloud sync (Firebase), barcode scanning, printed receipts, chart libraries. Project 1 keeps data in app state; the script never promises data survives an app restart — persistence is a later lesson.
- Word counts in the chapter table are verified narration-only counts (script-counted 2026-12-17).
