# Tutor LMS Pro admin — full study brief (2026-12-15)

Source: read-only survey of the entire Tutor LMS Pro admin on skillzversity.com (22 segments, menu order; nothing saved/changed by intent — one accidental assignment duplicate was created by a misclick in the builder and immediately deleted via its own confirmation, restoring original state). Chris's instruction: "study the entire section under tutor LMS Pro from the courses down to the very last feature under it study it segment by segment, section by section. Everything should be studied then when you are done studying it you can now create the most exact replica." Settings studied separately: tutor-settings-study-brief.md.

## Global patterns
- Shell: WP admin; "Tutor LMS Pro" submenu: Courses, Categories, Tags, [sep], Orders (badge 26), Subscriptions, Coupons, Students, Announcements, Assignments, Quiz Attempts, Q&A, Enrollment, Reports, Gradebook, Instructors, Withdraw Requests, [sep], Google Classroom, Zoom, Google Meet, Addons, Tools, Settings, What's New (badge 1).
- Content: light grey bg, white cards/tables, 1px borders, rounded corners, H1 top-left, primary blue buttons, outline secondaries, red destructive.
- List pattern: toolbar = Bulk Action dropdown + Apply (left); Filters button + sort icon + Search box (right). Filters = white popover (X close, 2–4 controls, Apply Filters). Table: sortable headers (chevrons), checkbox column + select-all, 20/page, footer pagination « ‹ Page n of m › ». Empty states: centred illustration + "No Data Found." (search fail: "No Courses Found. Try using different keywords." + Clear All).
- Badges: pills — green (Publish/Paid/Completed/Approved/Active), amber (Pending), grey (Draft/Incomplete), red/pink (Unpaid/Expired/Cancelled), purple (Bundle). Several are inline status dropdowns (Courses, Instructors, Reports Reviews).
- Row actions: text links (Edit/Details/Review/View), kebab ⋮ dark dropdown, or expand chevron. Dates "March 16, 2026 4:29 pm". Avatars photo or coloured initials.

## 1. Courses (page=tutor)
Header: H1 Courses; "New Bundle" outline + "New Course" primary. Columns: checkbox; Title (sortable; thumbnail, title→builder, meta "Topic: n Lesson: n Quiz: n Assignment: n"; bundles purple "n Courses"); Categories; Price (sale+struck regular / Free); Author (avatar+name); Date (sortable); status dropdown (Publish/Pending/Trash/Draft/Private) + View + kebab (Edit, Duplicate). Bulk: Publish/Pending/Draft/Trash. Filters: type (Courses & Bundles/Courses/Bundles), status w/ counts (All 32, Mine 9, Published 21, Draft 6, Pending 5, Scheduled 0, Private 0, Trash 9), All Categories, Publish Date picker. 32 items, 2 pages. Search ?search=.
### Course Builder (page=create-course&course_id=)
Full-screen React app, WP menu hidden; top bar: logo, 3 steps (1 Basics, 2 Curriculum, 3 Additional), "Generate with AI" gradient button, preview icon, Publish split-button (Switch to Draft, Move to Trash, Legacy Mode), X Exit. Main column + ~380px sidebar.
- Basics: Title (AI sparkle, clear X), Course URL + edit slug; Description TinyMCE (Visual/Code, Add media, Tutor ShortCode dropdown). Options card tabs: General (Difficulty Level dropdown, Public Course toggle, Q&A toggle), Content Drip (radio: by date / after X days / sequentially / after prerequisites / None), Enrollment (Maximum Student, Enrollment Period toggle, Pause Enrollment checkbox). Sidebar: Visibility (Public/Password Protected/Private) + Last updated, Schedule toggle; Featured Image dropzone (Upload Thumbnail, formats note; Replace/Remove); Intro Video "Add from URL"; Pricing Model radios Free/Paid; Purchase Options dropdown (One-time / Subscription only / Subscription & one-time / Membership only / All); Regular/Sale Price; Categories (search + scrollable checkbox tree ~29 + Add new); Tags token input; Author card; Instructors search.
- Curriculum: back arrow, heading, Expand All. Topic cards: 6-dot drag (keyboard-draggable), title, hover edit/duplicate/delete/collapse; edit = inline title + summary + Cancel/Ok. Item rows (lesson/quiz/assignment/live icons): drag, title, hover edit/duplicate/delete; delete = confirmation popover (warns submissions deleted). Topic footer: Lesson/Quiz/Assignment add buttons + kebab (Meet live lesson, Zoom live lesson, Import Quiz). Dashed "Add Topic"; Back/Next.
  - Lesson editor (full-screen modal "Lesson | Topic: …"): Name (AI icon), Content TinyMCE; right: Featured Image, Video URL card (source, edit/remove, thumbnail w/ duration, Replace Thumbnail), Video Playback Time h/m/s, Exercise Files upload, Lesson Preview toggle.
  - Quiz editor (3-pane modal; tabs Question Details / Settings): left quiz title + numbered question list (type icons) + "+" ; centre question title inline, Description, answer cards A/B/C (correct = green check), Add Option, explanation; right Question Type, Conditions (Multiple Correct, Answer Required, Randomize Choice), Points, Display Points. "+" type picker: True/False, Multiple Choice, Open Ended/Essay, Fill in the Blanks, Short Answer, Matching, Image Answering, Ordering. Settings: Time Limit (value+unit), Hide Quiz Time, Feedback Mode, Attempts Allowed, Passing Grade %, Max Questions to Answer; Advanced: Auto Start, Question Layout, Question Order, Hide Question Number, char limits (short 200, essay 500).
  - Assignment editor (modal): Title, Content TinyMCE; right: Attachments, Time Limit (value+unit), Deadline From Start toggle, Total Points, Minimum Pass Points, File Upload Limit, Max File Size (MB), Allow Resubmission (→ Max Attempts).
- Additional: Overview card (What Will I Learn?, Target Audience, Total Duration h/m, Materials Included, Requirements); Certificate card (Templates/Custom tabs, thumbnail grid: None, Default selected, Abstract/Decorative/Geometric/Minimal/Floating/Stripe; hover Preview/Select); sidebar: Prerequisites search, Attachments, Schedule Live Class (Create Zoom Meeting / Create Google Meet Link).

## 2. Categories (edit-tags.php?taxonomy=course-category)
WP taxonomy screen restyled. Left Add form: Name*, Slug, Parent dropdown, Description, Thumbnail upload. Right table (29, 2pp): bulk Delete; columns Image, Name (sortable, "—" hierarchy indent), Description, Slug, Count→filtered courses. Hover: Edit | Quick Edit | Delete | View. Edit: Name, Slug, Parent, Description, Thumbnail (Remove), Update, Delete. Quick Edit inline (Name, Slug, Update/Cancel).

## 3. Tags (taxonomy=course-tag)
Same minus hierarchy/image. Add: Name*, Slug, Description. Columns: Name, Description, Slug, Count. 68 items, 4pp. Quick Edit: Name, Slug, Update Tag, Cancel.

## 4. Orders (page=tutor_orders)
Columns: ID (#444, sortable), Name (avatar+link), Date, Method (Stripe…), Payment Status (Paid/Unpaid), Status (Completed/Incomplete), Total, Action (Edit; Invoice when paid). Bulk: Trash. Filters: status w/ counts (All 380, Incomplete 25, Completed 316, Cancelled 3, Trash 36, Pending 0), Payment Status (Paid/Unpaid/Failed/Refunded/Partially Refunded/Pending), Date. 23pp. Detail: back, "Order #444", Paid+Completed badges, "Updated by … at …", Cancel Order. Cards: Order Summary (thumb, title, "3 Courses", prices); Student (name, email, Billing Address); Payment (Paid badge, Subtotal "1 Item(s)", Discount, Total Paid, Refund button); Notes; Payment Method ("Gateway: Manual"); Order activities timeline + admin comment box + Post.

## 5. Subscriptions (page=tutor-subscriptions)
Empty state. Columns (populated): Subscription ID, Student, Plan/Course, Start/End, Status, Action. Bulk: Pending/Cancel/Active/Hold. Filters: Type (Course/Bundle/Site-wide/Category-based), status w/ counts (All, Manual, Pending, Active, On Hold, Expired, Cancelled), Date. Plans defined per-course (builder Purchase Options), referenced in Coupons Applies To (Membership Plans).

## 6. Coupons (page=tutor_coupons)
"Create Coupon" button. Columns: Title, Code, Type, Discount, Applies to, Usage, Validity, Status (Active/Inactive/Expired), Action (Edit). Bulk: Active/Inactive/Trash. Filters: status (All/Active/Inactive/Trash/Expired), Applies To (All courses and bundles, All courses, All bundles, Specific courses/bundles/category, All/Specific Membership Plans). Create/Edit: header "Update Coupon" + badge + Updated by; Cancel/Save. Left cards: Coupon Info (Method radios Code/Automatic locked on edit, Title, Code, Status), Discount (Type Percent/Amount, Value, Applies to, selected items + Add Items), Usage Limitation (limit total/per user checkboxes+counts), Minimum Purchase Requirements (none/min amount/min quantity radios), Validity (Starts datetime, Set end date toggle, Ends). Right: live preview ticket (title, "% OFF", code, "Valid until …") + Type/Details/Activity — updates as you type.

## 7. Students (page=tutor-students)
Columns: Students (avatar/initials+name), Email (green verified badge, "Email Verified" tooltip), Registration Date, Course Taken, actions Clear Sessions | Details. Bulk: Delete Permanently. Filters: All Courses, Date. ~240, 12pp. Details → Reports student profile.

## 8. Announcements (page=tutor_announcements)
Header panel: "Create Announcement / Notify all students of your course" + Add New Announcement. Columns: Title, Course, Date, Details (expand) + kebab (Edit/Delete). Bulk: Delete Permanently. Filters: All Courses, Date. Create/Edit modal: Select Course (single or all), Title*, Summary*, "Send push notification" checkbox, Cancel/Publish.

## 9. Assignments (page=tutor-assignments)
Submission-review list; empty here. Filters: All Courses, status (All/Pass/Fail/Pending), Start Date. Opens submission for marking (pass/fail vs Total/Minimum Pass Points from builder).

## 10. Quiz Attempts (page=tutor_quiz_attempts)
Columns: Student, Quiz Info (quiz+course), Date, Marks (earned/total), Result (Pass/Fail/Pending), Action Review. Bulk: Delete Permanently. Filters: All Courses, result, Date. Review: Course/Quiz titles; summary table (Attempt By, Date, Questions, Quiz Time, Attempt Time, Total Marks, Pass Marks %, Correct, Incorrect, Earned Marks %, Result); Quiz Overview table (No, Type, Questions, Given Answer, Correct Answer, Result, Review) with "Mark as correct"/"Mark as In correct"; Instructor Feedback + Update.

## 11. Q&A (page=question_answer)
Empty (0). Filters: All Courses, status (All/Read/Unread/Important/Archived), Date. Bulk: Delete Permanently. (Moderation states: read/unread, important/star, archive.)

## 12. Enrollment (page=enrollments)
"Enroll Students" button. Columns: Student, Course, Enroll Date, Status (Approved/Cancelled/Pending), row approve/cancel. Bulk: Approve/Cancel. Filters: All Courses, status w/ counts (All 850, Approved 751, Pending 0, Cancelled 99), Date. 43pp. Manual enrol: step 1 empty card "Select a course or a membership plan to enroll students" + Select Course (Enroll Now disabled); course picker modal (search, Name/Price, Bundle badges, hover Select, pagination); step 2 course summary (date/title/duration/students/Price/Payment Status Paid-Unpaid) + right "Add Students"/"Upload from CSV"; student picker modal (search, select-all, checkbox rows avatar/name/email, pagination "1 of 121", Cancel/Add); Enroll Now.

## 13. Reports (page=tutor_report; tabs Overview, Subscriptions, Courses, Reviews, Sales, Students; breadcrumb "LMS Reports / …")
- Overview: stat cards (Published Courses 15, Course Enrolled 777, Lessons 641, Quiz 0, Questions 81, Instructors 6, Students 233); Earning graph (date-range "Last 30 Days", metric toggles Total Earning/Course Enrolled/Total Refund/Total Discount, line chart); tables: Most popular courses, Last enrolled courses, Recent Reviews (Delete), New Registered students, New Registered Teachers.
- Subscriptions: stat cards (Total, Active, Expired, Cancelled, Total Revenue) + table.
- Courses: filters (search, date range); table Course/Students/Revenue/Rating + Details. Detail: header (thumb, title, stars, View Course), stats (Enrolled/Completed/Revenue/Reviews), chart, students table (Student, Enroll Date, Progress %, status), reviews list.
- Reviews: table (student, course, stars, text, date), inline status dropdown (Published/Unpublished), kebab Delete; filters course/rating/date.
- Sales: stats (Total Sales, Total Revenue, Refunds, Discounts), chart + date-range, orders table (Order, Student, Course, Date, Amount, Status).
- Students: table (Name+profile link, Email, Registration Date, Course Taken, Details). Detail: avatar initials, name, Email, User Name, Registered at, View Profile; 8 stat cards (Enrolled, Completed, In Progress, Reviews Placed, Total Lessons, Quizzes Taken, Assignments, Questions); course table (Course, Enroll Date, Lesson x/y, Quiz x/y, Assignment x/y, Progress % + Reset Progress, expand → Lesson/Quiz/Assignment columns with admin-toggleable completion checkboxes); Reviews section (empty state). No export buttons; filters = date-range/course/search.

## 14. Gradebook (page=tutor_gradebook)
Tabs: Overview (0), Grade Settings (0). Overview: Filters (All Courses, Date), search; empty state; populated = students × per-course grade columns. Grade Settings: Add New + "Import Sample Grade Data" link; Add New Grade modal (Grade Name, Percentage From, Percentage To, Grade Point, Cancel/Add Grade). No export visible.

## 15. Instructors (page=tutor-instructors)
"Add New" button. Columns: Instructor (avatar+name+"View profile"), Email, Courses count, Account Summary (Earnings/Withdrawal/Balance stacked), Commission (50%), Status inline dropdown (Pending/Approved/Blocked = approval flow), Action Edit. Bulk: Approve/Pending/Block. Filters: All Courses, status w/ counts (All 29…), Date. Edit modal: First/Last Name, Username (disabled), Email, Phone, Job Title, Commission type (Default/Fixed/Percent)+value, Bio rich editor, profile/cover uploads, Cancel/Update (inline validation). Add New: same + Password/Confirm + Create Instructor. Earnings in Account Summary column.

## 16. Withdraw Requests (page=tutor_withdraw_requests)
Columns: Instructor, Amount, Method (PayPal), Details (masked, click-to-view), Date, Status (Approved/Pending/Rejected). 1 request (Approved); actions appear on Pending rows. Filters: status, Date. No bulk.

## 17. Google Classroom (page=tutor-google-classroom)
Single setup card: info banner, dashed JSON credentials dropzone + Browse File, Load Credentials (disabled until file). Upload-then-connect flow.

## 18. Zoom (page=tutor_zoom)
Tabs Set API / Settings / Help. Set API: Account ID, Client ID, Client Secret (password), Save, Marketplace doc links; Settings gated until saved. Help: FAQ accordion (Server-to-Server OAuth app, scopes…).

## 19. Google Meet (page=google-meet)
Tabs Set API / Settings / Help. Set API: JSON credentials upload, read-only Redirect URI + Copy, Save & Connect. Settings: meeting-default toggles + Save. Help: FAQ accordion.

## 20. Addons (page=tutor-addons)
Search top-right. Card sections (icon, name, one-line desc, hover toggle; active blue): Active — Email, Gradebook, Certificate, Content Drip, Course Bundle, Assignments, Quiz, Google Classroom, Zoom, Google Meet, Calendar, Rest API, Multi Instructors, Course Preview, Tutor LMS Pro core…; Available — WooCommerce, Paid Memberships Pro, Restrict Content Pro, WPML, BuddyPress, Elementor, Divi, LearnDash migration, GamiPress, myCred, TranslatePress… Toggle = immediate AJAX enable/disable; some link to settings (Zoom/Meet/Classroom menu items appear when active).

## 21. Tools (page=tutor-tools; sub-nav Status, Import/Export, Tutor Pages, Rest API, Settings Log)
- Status: system-info table (WP/PHP/MySQL/server/Tutor versions, theme, memory, upload limits, active plugins) w/ ticks.
- Import/Export: Import dropzone (Tutor JSON/ZIP) + Import + options; Export checkboxes (Courses, Settings…) + Export → downloadable file.
- Tutor Pages: required pages table (Dashboard, Courses, Course Registration, Instructor Registration…) w/ dropdown/status + Create/Regenerate.
- Rest API: Add New; table User/API Key/Secret/Permission/Action (empty "No record available"); Generate API modal (User, Permission Read/Write/Read&Write, Generate Key — shown once).
- Settings Log: audit table (Date, User, Setting, Old value, New value), pagination.

## 22. What's New (page=tutor-whats-new)
Marketing/changelog: update banner (v4.2.4, Update Now/More info), hero "What's New 🥳 in Tutor LMS", "You are using Tutor LMS (v3.9.14)", Changelog (Update:/Fix: bullets, some Pro), rating footer. No controls beyond update buttons.

## Replica UX patterns
Instant inline status dropdowns; hover-revealed row actions/addon toggles; drag-drop topic/lesson ordering (keyboard support); AJAX builder saves w/ toasts ("Duplicated successfully"); destructive actions behind confirmation popovers/modals; live coupon preview; multi-step modal pickers (course → students) for enrolment; counted-status filter popovers; builder 3-step wizard + persistent Publish split-button.
