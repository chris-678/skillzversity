# Shopkeeper Tutorial — Capture Log

Prepared 2026-12-17 from browser-exported PDFs (browser-task:0bdac026-9ec7-58a6-8933-67719916c63f).

## Method note (important)

- The exported PDFs are Letter-portrait **print** renderings: rasterizing the PDF page crops the right ~55% of the landscape workspace. Each PDF instead embeds the full 1920×959 screenshot as an image XObject, so PNGs were produced by extracting that embedded image losslessly (`pdfimages -png`) — identical pixels to the live capture, no print crop, no margins.
- Artifact mapping verified by content: artifact `fN` = file ending `-(N-1).pdf` (`f1`/`-0.pdf` is the unassigned test export, ignored). Confirmed: f2/-1 shows DashboardPage selected in Pages (ch03-shot4), f3/-2 shows the Widget Palette (ch03-shot1).
- All 96 PNGs are 1920×959.

## Verification summary

- **Builder shots (70 files, ch03–ch12 + ch14): PASS.** Full desktop workspace in frame — top toolbar, left icon rail + panel, centre canvas with iPhone 18 Pro preview, right Properties/Actions panel. No panel cropped by print margins. Action-chain shots (Action Flow Editor overlay, toolbar/rail still visible) are readable at full resolution with punch-in (verified: ch07-shot5 stock-guard message "Not enough stock — only … available"; ch11-shot5 bar formula `total * 15 > 300 ? 300.0 : total * 15`).
- **Avatar: RESOLVED via account frame.** The builder top bar shows no avatar (zoom-verified), so `ch03-shot6-avatar.png` (FlutterFlow account/profile page: IC avatar + name, Account Verified) is included in the Chapter 3 orientation. Chris's email address appeared twice in that frame (Email Address field + sign-in method line); both occurrences are masked with clean field-background blocks (verified at 100% zoom — address fully covered, avatar and name visible).
- **Test Mode shots (26 files, ch01 + ch13): REBUILT FROM BROWSER SNAPSHOTS — PASS.** The print-PDF exports were black (Test Mode surface not rendered) and the Test Mode camera PNG downloads are unreachable (cloud-browser download storage has no tool route). The 26 frames were rebuilt from the browser snapshot set (`~/workspace/.hatch-browser/snapshots/browser-task:0bdac026-9ec7-58a6-8933-67719916c63f/`, 21:59–22:07 UTC window): phone region cropped (x 738–1172, y 102–948 of 1920×959, small bezel margin kept), browser "Screenshot downloaded" toast patched out (snackbar/bezel-matched fill; app snackbars intact), upscaled 2× Lanczos + mild unsharp to 868×1692 PNGs. Every frame's values visually verified against the F1–F8 expected list (see per-shot log; snapshot timestamps recorded). Softness: source phone region is ~434px wide upscaled to ~520px on the 1080p canvas — mild softness, all values and snackbar text legible.
- **Duplicates (expected/intentional reuse, frames serve both cues):** ch04-shot1 = ch04-shot4 (one frame shows all three data types); ch06-shot1 = ch06-shot6 (frame shows form canvas + productIndex parameter panel); ch03-shot2 = ch03-shot5 (Pages frame also shows rail + Widget Tree); ch14 shots reuse ch06/ch08/ch11 states by design (ch14-shot4b = ch06-shot4, ch14-shot4a = ch08-shot4, ch14-shot2 = ch08-shot6, ch14-shot3 = ch11-shot3, ch14-shot1 = ch11-shot4b). No other duplicates; no blank builder shots; no wrong-state builder shots found.
- **Known deviations carried from capture:** ch04-shot6 shows the products Default Value editor (seeded items not listed there; seeding happens outside App State defaults — seeded list is visible in Test Mode re-capture); ch07 product selector is a picker ListView, not a Dropdown; payment UI is Cash/Transfer/POS chips + "Sell on credit" switch; ch05 conditional colour lives on the status dot; ch09 filters are ChoiceChips. Narration fixes for ch05/ch07 are landing separately.

## Per-shot log

Status: OK = assembly-ready. Test Mode files (ch01/ch13) rebuilt from browser snapshots 2026-12-17 (source = snapshot crop, UTC time in Source column).

### Chapter 1 — Hero shots (Test Mode)
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch01-shot1.png | snap 22:06:14 | Finished Dashboard $14.25/$5.25, low stock 0, outstanding $0.00 | "Here is the finished shop tracker." | OK |
| ch01-shot2.png | snap 22:03:00 | Record Sale filled: Cola ×3 Cash, Total $5.25 | "Recording a sale takes seconds." | OK |
| ch01-shot3.png | snap 22:05:14 | Profit page bars: Food $7.00, Drinks $5.25, Household $9.00 | "See where the profit comes from." | OK |

### Chapter 3 — Setup (builder)
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch03-shot1.png | f3 | Workspace overview, DashboardPage, Widgets panel + Page properties | Orienting viewers in the builder | OK |
| ch03-shot2.png | f4 | Pages panel listing all 8 pages | The app's page map | OK |
| ch03-shot3.png | f6 | Create Blank Page dialog open | How a new page is added | OK |
| ch03-shot4.png | f2 | DashboardPage selected, Page Parameters/Route settings | Page-level settings | OK |
| ch03-shot5.png | f5 | Left rail icons with Pages/Widget Tree panels | The builder's main tools | OK (same frame as shot2) |
| ch03-shot6-avatar.png | account page | FlutterFlow profile: IC avatar + name, Account Verified; email masked (2 occurrences) | Chris's logged-in account | OK (masked) |

### Chapter 4 — Data & state
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch04-shot1.png | f7 | Data Types panel: Debtor, Product, Sale | Defining custom data types | OK |
| ch04-shot2.png | f9 | Product fields: name, costPrice, sellPrice, stock, category, threshold, soldQty | Modelling a product | OK |
| ch04-shot3.png | f10 | Sale fields: productName, qty, unitPrice, total, profit, payment, customer, soldAt, category, status | Modelling a sale record | OK |
| ch04-shot4.png | f8 | Debtor fields: customer, amount, productName, qty, dateText, saleIndex | Modelling a credit entry | OK (same frame as shot1) |
| ch04-shot5.png | f11 | App State variables list (products, sales, debtors, totals…) | App-wide state | OK |
| ch04-shot6.png | f12 | products Default Value editor (seeded items not listed) | Initial value setup | OK with deviation note |

### Chapter 5 — Products page
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch05-shot1.png | f13 | ProductsPage canvas | Products screen layout | OK |
| ch05-shot2.png | f14 | productsList ListView, Generate Dynamic Children (productItem ← products) | Dynamic children from a list | OK |
| ch05-shot3.png | f15 | nameText Set-from-Variable: productItem → name | Binding text to data | OK |
| ch05-shot4.png | f16 | priceText binding, 2-decimal formatting | Formatting money | OK |
| ch05-shot5.png | f17 | statusDot Fill Color If/Then/Else (0→red, ≤threshold→amber, else green) | Conditional colour | OK |
| ch05-shot6.png | f18 | searchField TextField selected | The search input | OK |
| ch05-shot7.png | f19 | restockButton actions: Update Item at Index + Snack Bar | The +10 restock action | OK |

### Chapter 6 — Product form
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch06-shot1.png | f20 | ProductFormPage canvas | Add/edit form layout | OK |
| ch06-shot2.png | f22 | nameField Keyboard Type: Text | Choosing a keyboard type | OK |
| ch06-shot3.png | f23 | categoryDropdown options (5 categories) | Dropdown options | OK |
| ch06-shot4.png | f24 | Save chain: validation → refusal snackbar; add-vs-edit branch → Navigate Back | Validation and branching | OK |
| ch06-shot5.png | f26 | Delete chain: Confirm Dialog → Remove Item → Snack Bar → Navigate Back | Confirming destructive actions | OK |
| ch06-shot6.png | f21 | Page Parameter productIndex (Integer), Route /productFormPage | Passing data between pages | OK (same frame as shot1) |

### Chapter 7 — Record a sale
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch07-shot1.png | f27 | RecordSalePage canvas | Sale screen layout | OK |
| ch07-shot2.png | f28 | pickerList Generate Dynamic Children (productItem ← products) | Product picker list | OK |
| ch07-shot3.png | f29 | Quantity stepper + Cash/Transfer/POS chips + "Sell on credit" switch | Quantity and payment inputs | OK |
| ch07-shot4a.png | f30 | Complete Sale chain 1/4: guard conditionals | Sale logic — guards | OK |
| ch07-shot4b.png | f31 | Complete Sale chain 2/4: stock/totals updates, Add Item to sales | Sale logic — updates | OK |
| ch07-shot4c.png | f34 | Complete Sale chain 3/4: credit branch, "Saved to credit book.", Navigate Back | Sale logic — credit | OK |
| ch07-shot4d.png | f33 | Complete Sale chain 4/4: zoomed-out full-chain overview | The complete sale logic | OK |
| ch07-shot5.png | f32 | Stock-guard Snack Bar: "Not enough stock — only [stock] available" | The stock-guard message | OK |

### Chapter 8 — Dashboard
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch08-shot1.png | f35 | DashboardPage canvas | Dashboard layout | OK |
| ch08-shot2.png | f36 | Today's Sales binding: formatNumber(salesTodayTotal) | Binding a total to App State | OK |
| ch08-shot3.png | f37 | Low-stock count colour If/Then/Else (>0 #d97706, else #111827) | Conditional text colour | OK |
| ch08-shot4.png | f38 | Record Sale button: Navigate To RecordSalePage, Allow Back ON | Navigation with back allowed | OK |
| ch08-shot5.png | f40 | recentSalesList Generate Dynamic Children (saleItem ← sales) | Recent-sales list binding | OK |
| ch08-shot6.png | f42 | SalesHistoryPage AppBar: Show Default Button ON | The automatic back button | OK |

### Chapter 9 — Sales history
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch09-shot1.png | f41 | SalesHistoryPage canvas | History layout | OK |
| ch09-shot2.png | f44 | Filter ChoiceChips On Selected → Update Page State historyFilter | Filtering by period | OK |
| ch09-shot3.png | f45 | salesList Generate Dynamic Children (saleItem ← sales) | History list binding | OK |
| ch09-shot4a.png | f46 | Delete-sale chain 1/2: stock/soldQty restore, totals subtract | Undoing a sale cleanly | OK |
| ch09-shot4b.png | f47 | Delete-sale chain 2/2: Remove Item, "Sale deleted, stock restored" | Undoing a sale cleanly | OK |

### Chapter 10 — Low stock
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch10-shot1.png | f48 | LowStockPage canvas | Low-stock layout | OK |
| ch10-shot2.png | f49 | lowStockList Generate Dynamic Children + row visibility filter | Filtering a list by condition | OK |
| ch10-shot3.png | f50 | Count binding: "Products needing restock: ${…stock <= threshold…length}" | Counting with a filter expression | OK |
| ch10-shot4.png | f51 | Restock chain: Update Item at Index + "Restocked +10" | Restocking from the alert list | OK |

### Chapter 11 — Profit
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch11-shot1.png | f52 | ProfitPage canvas | Profit layout | OK |
| ch11-shot2a.png | f53 | Today profit binding formatNumber(profitTodayTotal) | Today profit total | OK |
| ch11-shot2b.png | f54 | Week profit binding profitWeekTotal | Week profit total | OK |
| ch11-shot3.png | f55 | Best-seller binding: sort by soldQty → name + units sold | Finding the best seller | OK |
| ch11-shot4a.png | f57 | Bar track: Width 300, Height 14 | Sizing the bar track | OK |
| ch11-shot4b.png | f58 | Bar track Child Alignment X −1, Y 0 (centre-left) | Anchoring the bar track | OK |
| ch11-shot5.png | f60 | Fill width Inline Function: total*15 > 300 ? 300 : total*15 | Scaling a bar to data, capped | OK |

### Chapter 12 — Credit book
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch12-shot1.png | f61 | DebtorsPage canvas | Credit-book layout | OK |
| ch12-shot2.png | f62 | Outstanding binding: fold of debtor amounts | Summing a list | OK |
| ch12-shot3.png | f63 | Debtor row binding: debtorItem → customer | Binding a debtor row | OK |
| ch12-shot4a.png | f64 | Mark-as-Paid chain 1/7: sale status → Paid, payment Cash | Settling a credit sale | OK |
| ch12-shot4b.png | f65 | Mark-as-Paid chain 2/7: today totals add | Settling a credit sale | OK |
| ch12-shot4c.png | f66 | Mark-as-Paid chain 3/7: week totals add | Settling a credit sale | OK |
| ch12-shot4d.png | f67 | Mark-as-Paid chain 4/7: profit totals add | Settling a credit sale | OK |
| ch12-shot4e.png | f68 | Mark-as-Paid chain 5/7: profit week add | Settling a credit sale | OK |
| ch12-shot4f.png | f69 | Mark-as-Paid chain 6/7: Remove Item from debtors | Settling a credit sale | OK |
| ch12-shot4g.png | f70 | Mark-as-Paid chain 7/7: "Marked as paid. Sale added to today's totals." | Settling a credit sale | OK |
| ch12-shot5.png | f71 | Empty state: "No one owes you money right now." (visible when count == 0) | The empty state | OK |

### Chapter 13 — Test Mode live run (snapshot crops, values visually verified)
| File | Source | Expected state | Teaching point | Status |
|---|---|---|---|---|
| ch13-shot1.png | snap 21:59:56 | Start: $0.00/$0.00, low stock 2, outstanding $0.00, "No sales yet today" | The fresh app | OK |
| ch13-shot2.png | snap 22:00:22 | F1 search "cola" → only Cola 500ml | Live search filtering | OK |
| ch13-shot3.png | snap 22:00:38 | F1 empty save refused: "Please check: name is required…" | Validation in action | OK |
| ch13-shot4.png | snap 22:01:30 | F1 Test Soap added ($2.00, Stock 10) | Adding a product | OK |
| ch13-shot5.png | snap 22:01:58 | F1 Test Soap edited to $2.50 | Editing a product | OK |
| ch13-shot6.png | snap 22:02:06 | F1 Test Soap restocked → Stock 20 | One-tap restock | OK |
| ch13-shot7.png | snap 22:02:20 | F1 delete Confirm Dialog "Delete product?" | The delete confirmation | OK |
| ch13-shot8.png | snap 22:02:28 | F1 deleted; 6 seeded products remain | Deleting safely | OK |
| ch13-shot9.png | snap 22:03:07 | F2 Cola ×3 Cash → $5.25/$2.25 | First sale updates everything | OK |
| ch13-shot10.png | snap 22:03:15 | F2 Cola stock 21 | Stock decremented | OK |
| ch13-shot11.png | snap 22:03:48 | F3 Body Lotion ×5 refused: "Not enough stock — only 3 available" | The stock guard | OK |
| ch13-shot12.png | snap 22:04:04 | F4 Milk Tin ×2 Transfer → $12.25/$4.25 | Totals accumulate | OK |
| ch13-shot13.png | snap 22:04:11 | F4 History entries with times | Timestamped history | OK |
| ch13-shot14.png | snap 22:04:46 | F5 Detergent credit (Amina): sales unchanged, outstanding $9.00, low stock 3 | Credit ≠ sales | OK |
| ch13-shot15.png | snap 22:04:54 | F5 Credit Book: Amina owes $9.00 | The credit entry | OK |
| ch13-shot16.png | snap 22:05:20 | F6 Mark as Paid → $21.25/$7.25, outstanding $0.00 | Settling credit | OK |
| ch13-shot17.png | snap 22:05:14 | F6 Profit: best seller Cola 3 units; Food $7.00/Drinks $5.25/Household $9.00 | Profit analytics | OK |
| ch13-shot18.png | snap 22:05:28 | F7 History latest-first (3 entries) | Reading the ledger | OK |
| ch13-shot19.png | snap 22:05:34 | F7 Milk Tin sale deleted, stock restored | Delete restores stock | OK |
| ch13-shot20.png | snap 22:05:42 | F7 Dashboard $14.25/$5.25 | Totals roll back | OK |
| ch13-shot21.png | snap 22:05:49 | F8 "Products needing restock: 3" (5/3/0) | The restock list | OK |
| ch13-shot22.png | snap 22:06:14 | F8 restocked: low stock 0 dark, $14.25/$5.25 | Alerts cleared | OK |
| ch13-shot23.png | snap 22:06:34 | F8 final Profit $5.25 (Food $0.00, Drinks $5.25, Household $9.00) | The final numbers | OK |

### Chapter 14 — Mistakes visuals
| File | Source | State | Teaching point | Status |
|---|---|---|---|---|
| ch14-shot1.png | f59 | Bar track Child Alignment (X −1, Y 0) | Full-width-at-zero trap and fix | OK (reuse of ch11-shot4b state) |
| ch14-shot2.png | f43 | AppBar Show Default Button ON | Missing-back-button mistake | OK (reuse of ch08-shot6 state) |
| ch14-shot3.png | f56 | Set-from-Variable binding panel | Typed text vs live binding | OK (reuse of ch11-shot3 state) |
| ch14-shot4a.png | f39 | Navigate To with Allow Back | Choosing the right navigation | OK (reuse of ch08-shot4 state) |
| ch14-shot4b.png | f25 | Navigate Back in Save chain | Choosing the right navigation | OK (reuse of ch06-shot4 state) |

## Assembly readiness

- Builder chapters (03–12, 14): **assembly-ready** — 70 PNGs at 1920×959, full workspace, verified states.
- Test Mode chapters (01, 13): **assembly-ready** — 26 snapshot-crop PNGs at 868×1692, values verified per frame; phone crops are composited large on navy at assembly.
- Avatar: `ch03-shot6-avatar.png` included in Chapter 3 orientation; email masked per Chris's tutorial rule.
