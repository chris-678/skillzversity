# Tutor data map (staging, verified 2026-12-15)

- Courses: post_type `courses` (26). Meta: `_tutor_course_price_type` (paid/free), `_tutor_course_level`, `tutor_course_price`, `tutor_course_sale_price`, `tutor_course_benefits`, `tutor_course_requirements`, `tutor_course_target_audience`, `tutor_course_material_includes`, `_tutor_course_product_id` (check per course). Categories: taxonomy `course-category`. Instructor: post_author.
- Topics: post_type `topics`, post_parent = course ID, menu_order = order.
- Lessons: post_type `lesson` (670), post_parent = topic ID, meta `_video` (serialized: source, source_video_id, etc.), `_tutor_lesson_preview` maybe.
- Quizzes: post_type `tutor_quiz` (24), post_parent = topic ID. Questions in table `wp8o_tutor_quiz_questions` (81 rows): quiz_id, question_title, question_type (multiple_choice/true_false/short_answer...), question_settings (serialized: points, etc.). Answers in `wp8o_tutor_quiz_question_answers`: belongs_question_id, answer_title, is_correct.
- Enrollments: post_type `tutor_enrolled` (1,133), post_author = student, post_parent = course, post_status completed/pending.
- Progress: usermeta `_tutor_completed_lesson_id_{course_id}` serialized array of completed lesson IDs. Also `_tutor_completed_quiz_id_{course_id}` maybe.
- Users: 1,206 total; instructors role `tutor_instructor` (6).
- Products: 7 WooCommerce products linked to courses.

Migration verification targets: 26 courses, 670 lessons, 24 quizzes (81 questions), 1,133 enrollments, progress rows = sum of completed lesson arrays.
