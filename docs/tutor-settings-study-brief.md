# Tutor LMS Settings — study brief (2026-12-15)

Source: read-only survey of https://skillzversity.com/wp-admin/admin.php?page=tutor_settings (all 15 tabs; nothing changed/saved). Chris's instruction: "i wanted our lms settings page to render like this page" + "study the entire section before rebuilding".

## Chrome / layout
- Sticky white header: "Settings" title left (~26px), centred settings-search box (magnifier, shortcut Ctrl/⌥+S or Alt+S), global "Save Changes" button right (grey/disabled until dirty; single global save, no per-card saves, no bottom bar).
- Two-column body: left settings nav ~300px (very light grey, hairline separator, sticky, own scroll), right content pane (light grey page bg).
- Left nav: vertical list, ~44px rows, 15px text, small grey line-icon left. Active item: white rounded pill/card, blue icon+text. Monetization has 4 indented children (Subscriptions, Payment Methods, Taxes, Checkout) with no icon. Tab order: General, Course, Monetization, Subscriptions, Payment Methods, Taxes, Checkout, Design, Advanced, Gradebook, Email, Notifications, Authentication, Certificate, License.
- Content pattern: tab title ~24px; "Reset to Default" (circular-arrow icon) top-right of content pane on most tabs (absent on License). Subsections: semibold heading ~16px above a white card (1px light border, ~8px radius, ~24px padding). Rows separated by hairlines: left ~55–60% label (14–15px medium, near-black) + grey description (13px muted) beneath; right control. Toggles: right-aligned pills ~40×22 (blue on / grey off). Selects/inputs white, light border, ~6px radius, ~260–320px; number inputs ~90px with spinners, some with suffix unit (%/$). Radio groups stacked in right column, bold label + grey explanation. Cards stack with 24–32px gaps. WP admin sans; palette: white cards, light grey page, hairline borders (#dcdcde family), dark slate text, muted descriptions, Tutor blue actives, red only destructive.

## Tabs & fields
### General (general)
- General: Dashboard Page (select); Terms and Conditions Page (select); Privacy Policy (select).
- Others: Enable Marketplace (toggle); Pagination (number, items per page).
- Instructor: Publish Course (toggle); Publish Course Review (toggle); Redirect Instructor to Instructor Dashboard After Course Publish (toggle); Become Instructor Button (text); Instructor Registration Form (select); Featured Instructors List (toggle).

### Course (course)
- Course: Course Visibility (toggle); Course Content Access (toggle); Content Summary (toggle); Spotlight Mode (toggle); Auto Complete Course on All Lesson Completion (toggle); Course Completion Process (radio Flexible/Strict w/ descriptions); Course Retake (toggle); Publish Course Review on Admin's Approval (toggle); Redirect Instructor to "My Courses" once Publish clicked (toggle); Attachment Open Mode (radio Download/View in new tab); Enrollment Expiration (toggle); Enable Course Gifting (toggle).
- Lesson: WP Editor for Lesson (toggle); Video Lesson Completion Control (toggle); Set Required Percentage (number); Automatically Load Next Course Content (toggle); Enable Lesson Comment (toggle).
- Quiz: When time expires (radio Auto Submit/Auto Abandon); Correct Answer Display Time (number, seconds); Default Quiz Attempt limit (number; 0=unlimited); Show Quiz Previous Button (toggle); Final Grade Calculation (radio Highest/Average/First/Last); Hide Quiz Details From Students (toggle).
- Assignment: Final Grade Calculation (same 4 radios).
- Video: Preferred Video Source (checkbox group: HTML5, External URL, YouTube, Vimeo, Embedded, Shortcode); Use Tutor Player for YouTube (toggle); Use Tutor Player for Vimeo (toggle).

### Monetization (monetization)
- Options: Select Monetization Engine (select); Enable Paywall (toggle); Display Course Price (toggle).
- Currency: Select Currency; Currency Position; Thousand Separator; Decimal Separator; Number of Decimals.
- Revenue Sharing: Admin Commission (%); Instructor Commission (%) — total 100 note.
- Fees: Deduct Fees (toggle); Fees Type (select); Fees Amount (number).
- Withdraw: Minimum Withdraw Amount (number); Withdraw Method (checkboxes Bank Transfer/PayPal/eCheck).
- Invoice: Enable Invoice (toggle); Invoice Prefix; Company Name; Company Address (textarea).

### Subscriptions (ecommerce_subscription)
- Membership Plans card: empty state + "New Membership Plan" primary button.
- Options: Pricing Page (select); Allow Students to Cancel Anytime (toggle); Allow Early Renewal (toggle); Membership-Only Mode (toggle); Skip Payment for Free Plans (toggle).

### Payment Methods (ecommerce_payment)
- Gateway accordion cards (drag grip, logo/name, enable toggle, settings expander): PayPal (Merchant Email, Client ID, Secret Key masked, Test Mode toggle, webhook URL w/ copy); Stripe (Publishable Key, Secret Key, Webhook Secret, Test Mode); Razorpay (Key ID/Secret, Test Mode); Mollie (API Key, Test Mode); Paystack (Public Key, Secret Key, Test Mode); WooPayments (info card); Offline Payment (Instructions textarea).

### Taxes (ecommerce_tax)
- Empty state card: illustration, "No tax rates found", "Add Tax Rate" button; tax-inclusive/exclusive note.

### Checkout (ecommerce_checkout)
- Checkout Page: Checkout Page (select); Success Page (select); Failure Page (select).
- Checkout Options: Enable Guest Checkout; Require Phone Number; Show Order Notes; Enable Coupon (toggles).

### Design (design)
- Course Page: Course Layout (visual radio cards Classic/Modern/Minimal w/ thumbnails); Course Sidebar (visual radios Right/Left/No Sidebar); Page Features (sortable pill list w/ drag grips + eye toggles, 19 items); Show Course Thumbnail (toggle); Show Instructor Info (toggle).
- Colors: Color Presets (swatch rows w/ radio); color well + hex pairs: Primary, Primary Hover, Text, Muted Text, Background, Border, Success, Warning, Danger; "Show More" expands more (Primary Light, Primary Extra Light, Secondary, Dark, Light...).
- Additional Settings: Enable Dark Mode (toggle); Font Family (select); Base Font Size (number); Border Radius (number/select).

### Advanced (advanced)
- Course Builder Fields Visibility Control: matrix table, groups Basics/Curriculum/Additional, fields × Admin/Instructor checkbox columns.
- Course: Enable Course Reviews; Enable Q&A; Enable Announcements (toggles).
- Base Permalink: Course Base; Lesson Base; Quiz Base (slug inputs w/ site URL prefix).
- Options: Enable Course Search; Enable Course Filter (toggles); Courses Per Page (number).
- Content Security: Enable Content Protection; Disable Right Click; Watermark Videos (toggles).
- AI Studio: Enable AI Studio (toggle); AI Provider (select); API Key (masked); Model (select).

### Gradebook (tutor_gradebook)
- Gradebook Settings: Enable Gradebook; Show Grade to Students (toggles); Passing Percentage (number).
- Grade Scale: editable table (Grade, Min %, Max %), rows A–F, add/remove.

### Email (email_notification)
- Default Configuration: From Name; From Email; Email Header (Edit link); Email Footer (Edit link).
- Manual Email: Compose button → panel (recipient select, subject, message).
- Email to Students (toggles w/ info icons, some Edit links): Course Enrolled, Course Completed, Quiz Submitted, Assignment Submitted, Certificate Earned, Order Completed, Subscription Renewed.
- Email to Instructors: New Enrolment, Course Approved, Course Rejected, Withdraw Requested, New Review.
- Email to Admin: New Instructor Registration, New Course Submitted, New Order, Withdraw Request.
- Email Cron Settings: Enable Email Cron (toggle); Cron Interval (select); Emails Per Batch (number).

### Notifications (tutor_notifications)
- Matrix rows: event × On Site / Push checkboxes. Student: Course Enrolled, Course Completed, Quiz Graded, Assignment Graded, Certificate Earned, Announcement Posted, Removed From Course (Push only). Instructor: New Enrolment, New Review. Admin: New Instructor Registration.

### Authentication (authentication)
- Login & Registration: Enable Student Registration; Enable Instructor Registration; Auto Approve Instructors (toggles); Login Page; Registration Page; Redirect After Login (selects).
- Social Login: Enable Google Login + Client ID/Secret (masked); Enable Facebook Login + App ID/Secret (masked).
- Password Settings: Minimum Password Length (number); Require Strong Password (toggle); Password Expiry days (number).
- Two-Factor Authentication: Enable 2FA (toggle); 2FA Method (select Email/Authenticator App).

### Certificate (tutor_certificate)
- Inner tabs: All Certificates / Certificate Settings (underline tabs).
- All Certificates: template gallery grid (thumbnail cards, Use Template/Preview), "Add New" button.
- Certificate Settings: Enable Certificates; Certificate Verification (toggles); Verification Page (select); Show QR Code (toggle); Default Certificate Template (select); Signature (image upload w/ preview); Signature Name; Signature Title.

### License (license)
- Centred card: branding, active status (green), masked License Key, Activated On / Expires read-only, red-outline Deactivate button. No Reset to Default.

## Rebuild notes
- One global dirty-state save in sticky header; per-tab Reset to Default top-right (absent on License).
- Field-row variants: standard label+desc/control; full-width stacked (textareas, radio groups w/ descriptions, checkbox groups); specials: gateway accordions, visibility matrix, grade-scale table, sortable feature pills, visual radio thumbnails, color well+hex, empty states w/ illustration+CTA, certificate gallery, inner tab bar.
- Header settings-search w/ shortcut, centred.
- URLs: admin.php?page=tutor_settings&tab_page=<slug>.
