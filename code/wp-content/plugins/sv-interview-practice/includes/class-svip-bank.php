<?php
/**
 * Question bank for the Interview Practice Studio.
 * Seeded into the svip_question_bank option on install so Chris/admin can
 * extend it from Tools, Interview Practice. Each item:
 * track, level (entry|mid|senior|all), type (behavioural|technical|role),
 * topic (gap-to-course mapping), question, strong (what a strong answer
 * covers, used by the grader and the coached retry).
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVIP_Bank {

    public const OPTION = 'svip_question_bank';

    public static function tracks(): array {
        $tracks = [];
        foreach (self::groups() as $groupTracks) {
            foreach ($groupTracks as $slug => $label) {
                $tracks[$slug] = $label;
            }
        }
        return $tracks;
    }

    /** Picker groups, in display order. Every track lives in one group. */
    public static function groups(): array {
        return [
            'Data and Tech' => [
                'data-analyst' => 'Data Analyst',
                'excel' => 'Excel',
                'sql' => 'SQL',
                'power-bi' => 'Power BI',
                'business-analyst' => 'Business Analyst',
                'software-developer' => 'Software Developer',
                'it-support' => 'IT Support',
                'cybersecurity' => 'Cybersecurity',
                'ai-machine-learning' => 'AI and Machine Learning',
            ],
            'Business and Office' => [
                'project-manager' => 'Project Manager',
                'product-manager' => 'Product Manager',
                'admin-office-assistant' => 'Admin and Office Assistant',
                'virtual-assistant' => 'Virtual Assistant',
                'finance-accounting' => 'Finance and Accounting',
                'human-resources' => 'Human Resources',
                'banking-financial-services' => 'Banking and Financial Services',
                'data-entry' => 'Data Entry',
                'receptionist' => 'Receptionist',
            ],
            'Marketing and Creative' => [
                'digital-marketing' => 'Digital Marketing',
                'social-media-manager' => 'Social Media Manager',
                'graphic-designer' => 'Graphic Designer',
                'content-writer' => 'Content Writer',
            ],
            'People and Service' => [
                'customer-service' => 'Customer Service',
                'sales' => 'Sales',
                'retail-store-associate' => 'Retail and Store Associate',
                'warehouse-logistics' => 'Warehouse and Logistics',
                'healthcare-support' => 'Healthcare Support',
                'teaching-education' => 'Teaching and Education',
                'hospitality-food-service' => 'Hospitality and Food Service',
                'security-guard' => 'Security Guard',
            ],
            'Any Job' => [
                'general' => 'General Interview',
            ],
        ];
    }

    public static function levels(): array {
        return [
            'entry' => 'Entry level',
            'mid' => 'Mid level',
            'senior' => 'Senior level',
        ];
    }

    /** Seed bank. Compact rows: [level, type, topic, question, strong points]. */
    private static function seed(): array {
        $rows = [
        'data-analyst' => [
            ['all','behavioural','communication','Tell me about yourself and why you want this data analyst role.','Clear story: background, one proof point, why this role, why now.'],
            ['entry','technical','data cleaning','A spreadsheet has duplicate rows, missing values and dates in three formats. How do you clean it before analysis?','Steps in order: copy raw data, remove duplicates, handle missing values with a reason, standardise dates, check totals after cleaning.'],
            ['entry','technical','excel','What is the difference between a mean and a median, and when would you report the median?','Mean is the average, median is the middle value. Median resists outliers, for example income or house prices.'],
            ['mid','technical','sql','Sales dropped 20 percent last month. How would you investigate the cause?','Break the drop down by product, region, channel and customer type. Compare with the same month last year. Check data quality first. Form a short list of likely causes and test each one.'],
            ['mid','role','dashboards','A manager asks for a dashboard but cannot say what decisions it should support. What do you do?','Ask about the decisions, the audience and how often they check. Agree a small set of measures. Show a draft early and iterate.'],
            ['all','behavioural','communication','Tell me about a time your analysis changed a decision.','Situation, task, action, result. Name the decision, your evidence and what changed because of it.'],
            ['entry','technical','data analysis','What is a primary key, and why does it matter when you join tables?','A primary key uniquely identifies each row. Joining on the wrong key duplicates or drops rows, so totals become wrong.'],
            ['mid','technical','data visualization','When would you use a bar chart instead of a line chart?','Bar charts compare categories. Line charts show change over time. Sorting bars and labelling values helps the reader.'],
            ['senior','role','stakeholder management','Two departments disagree about which number is correct. How do you resolve it?','Trace both numbers to source, agree definitions in writing, publish one trusted version and document the logic.'],
            ['all','behavioural','communication','Describe a mistake you found in your own work. How did you handle it?','Own it early, explain the impact, fix it, tell the people affected and add a check so it does not repeat.'],
            ['entry','technical','excel','How would you check that your analysis is correct before sending it?','Reconcile totals to source, spot-check a few rows by hand, test edge cases, compare with a previous period.'],
            ['mid','technical','python','You receive the same report request every week. How do you automate it?','Template the steps, script the repeatable parts in Excel, Power Query, SQL or Python, add checks and document how to run it.'],
            ['senior','technical','data modeling','How do you design a data model for a sales dashboard used by three teams?','One fact table for sales events, dimension tables for product, customer and date, agreed definitions, tested measures.'],
            ['all','role','kpi reporting','What makes a good KPI, and can you give an example?','Tied to a decision, measurable, has an owner and a target, hard to game. Example with a clear definition.'],
            ['entry','behavioural','communication','You do not know the answer to a question in a meeting. What do you say?','Be honest, say what you do know, commit to finding out and follow up when promised.'],
            ['mid','technical','sql','Explain the difference between correlation and causation with an example.','Two things moving together does not prove one causes the other. Example such as ice cream sales and drowning both rising in summer.'],
            ['senior','behavioural','stakeholder management','Tell me about a time you pushed back on a request from a senior leader.','Respectful, evidence first, offer an alternative, agree the decision and document it.'],
            ['all','role','data analysis','Why should we hire you for this role?','Match your proof to their needs: skills, one or two results, how you work, and genuine interest in their problems.'],
        ],
        'excel' => [
            ['entry','technical','excel','What is the difference between VLOOKUP and XLOOKUP, and which do you prefer?','XLOOKUP searches in any direction, handles missing values cleanly and defaults to exact match. VLOOKUP only looks right and breaks when columns move.'],
            ['entry','technical','pivot tables','How do you build a pivot table to show total sales by region and month?','Select clean data, insert pivot table, region in rows, month in columns, sales in values, check the grand total against the source.'],
            ['all','technical','formulas','Explain absolute and relative cell references with an example.','Relative references move when copied. Absolute references with dollar signs stay fixed, for example a tax rate cell.'],
            ['mid','technical','data cleaning','A column of numbers is stored as text and your SUM returns zero. How do you fix it?','Check for leading spaces or apostrophes, convert with VALUE or text to columns, then re-check totals.'],
            ['mid','technical','excel','How would you find and remove duplicate customer records safely?','Keep a copy of the raw data, sort or use conditional formatting to see duplicates, decide which record wins, remove duplicates and count rows before and after.'],
            ['entry','technical','formulas','Write the logic for an IF formula that labels orders over 1000 as Large and the rest as Small.','IF with a condition, a value when true and a value when false. Mention testing boundary values like exactly 1000.'],
            ['senior','role','dashboards','How do you design an Excel dashboard that managers will actually use?','One screen, the key numbers first, clear labels, consistent colours, filters that work, and a refresh process anyone can follow.'],
            ['mid','technical','pivot tables','Your pivot table totals do not match the source data. What do you check?','Filters left on, new rows outside the source range, numbers stored as text, and whether the pivot was refreshed.'],
            ['all','behavioural','communication','Tell me about a spreadsheet you built that saved your team time.','The problem, what you built, how long it took before and after, and who uses it now.'],
            ['entry','technical','excel','What do COUNT, COUNTA and COUNTIF each do?','COUNT counts numbers, COUNTA counts non-empty cells, COUNTIF counts cells matching a condition.'],
            ['mid','technical','data cleaning','How do you split a full name column into first name and last name?','Text to columns, or LEFT and FIND formulas, or Flash Fill. Handle middle names and extra spaces, then spot-check.'],
            ['senior','technical','excel','A workbook has become slow and full of errors. How do you rebuild it?','Audit formulas, remove volatile functions, replace hard-coded values, separate inputs, calculations and outputs, add checks and document it.'],
            ['all','role','reporting','How do you make a report easy for a busy manager to read?','Headline first, the answer at the top, small tables, clear titles, units shown, and detail below for those who want it.'],
            ['entry','technical','formulas','How do you calculate the average of sales only for the North region?','AVERAGEIF with the region column as the range, North as the criteria and sales as the average range.'],
            ['mid','technical','excel','Explain what a named range is and why you would use one.','A friendly name for a cell or range. Formulas become readable and updates happen in one place.'],
            ['senior','behavioural','stakeholder management','A colleague keeps overwriting your formulas with typed values. How do you handle it?','Talk first, protect formula cells, add an input area with clear labels and agree a simple process.'],
            ['all','technical','data cleaning','What checks do you run before sharing a workbook with leadership?','Totals reconcile, no error values, dates and numbers formatted, print area set, sources and date noted.'],
            ['mid','role','kpi reporting','How would you track weekly KPIs in Excel for a small team?','One input sheet, one calculation area, a simple trend chart, traffic light formatting against target and a fixed weekly update routine.'],
        ],
        'sql' => [
            ['entry','technical','sql','What is the difference between WHERE and HAVING?','WHERE filters rows before grouping. HAVING filters groups after GROUP BY, for example groups with more than 10 orders.'],
            ['entry','technical','sql','Write a query to show each customer and their total order amount, highest first.','SELECT customer, SUM(amount) from orders, GROUP BY customer, ORDER BY the total descending.'],
            ['all','technical','sql','Explain INNER JOIN and LEFT JOIN with an example.','INNER JOIN keeps only matching rows in both tables. LEFT JOIN keeps every row from the left table and fills gaps with NULL.'],
            ['mid','technical','sql','How do you find duplicate email addresses in a users table?','GROUP BY email with HAVING COUNT greater than 1. Mention trimming spaces and case before grouping.'],
            ['mid','technical','sql','What does SELECT DISTINCT do, and when can it hide a problem?','It removes duplicate rows from the result. It can hide a bad join that multiplied rows instead of fixing the join.'],
            ['entry','technical','databases','What is a primary key and what is a foreign key?','A primary key uniquely identifies a row. A foreign key links to a primary key in another table and protects the relationship.'],
            ['senior','technical','sql','A query that used to run in seconds now takes minutes. How do you investigate?','Check the execution plan, missing indexes, growing tables, functions on indexed columns and unnecessary columns or joins.'],
            ['mid','technical','sql','How do you get the second highest salary from an employees table?','Order by salary descending with limit and offset, or use a window function. Handle ties honestly.'],
            ['all','behavioural','communication','Tell me about a query you wrote that answered an important business question.','The question, the tables you used, how you checked the result and the decision it informed.'],
            ['entry','technical','sql','What is the difference between COUNT of a column and COUNT of all rows?','Counting all rows includes rows with NULLs. Counting a column skips NULL values in that column.'],
            ['mid','technical','sql','Explain UNION and UNION ALL.','UNION combines results and removes duplicates. UNION ALL keeps duplicates and is faster. Column counts and types must match.'],
            ['senior','role','data modeling','How do you decide what belongs in a fact table versus a dimension table?','Facts hold measurable events and numbers. Dimensions hold descriptive context like product, customer and date.'],
            ['all','technical','sql','How do you handle NULL values when calculating an average order value?','Decide what NULL means first. Use COALESCE only when zero is truly correct, and report how many rows were excluded.'],
            ['entry','technical','sql','Write a query to list orders placed in January 2026.','Filter on the order date with a range from 2026-01-01 to before 2026-02-01, which uses indexes better than extracting month parts.'],
            ['mid','technical','sql','What is a subquery, and when would you use a CTE instead?','A subquery is a query inside a query. A CTE names a step, reads top to bottom and can be reused, which helps complex logic.'],
            ['senior','behavioural','stakeholder management','A stakeholder says your numbers are wrong. Walk me through your response.','Stay calm, reproduce their number, trace both to source, agree definitions and fix or explain the difference in writing.'],
            ['all','role','sql reporting','How do you make sure a SQL report is correct before sharing it?','Reconcile row counts and totals to source, test joins for duplication, check a few records by hand and note the date range.'],
            ['mid','technical','sql','Explain window functions and give one use case.','They calculate across related rows without collapsing them. Example: ranking customers by spend within each region with ROW_NUMBER.'],
        ],
        'power-bi' => [
            ['entry','technical','power bi','What is the difference between Power Query and DAX in Power BI?','Power Query cleans and shapes data before loading. DAX creates measures and calculations inside the model.'],
            ['entry','technical','dax','Explain the difference between a measure and a calculated column.','A measure calculates at query time based on filters. A calculated column is stored row by row and increases model size.'],
            ['all','technical','data modeling','Why does a star schema work well in Power BI?','One fact table linked to simple dimension tables. Filters flow clearly, measures are easier and performance is better.'],
            ['mid','technical','dax','What does CALCULATE do in DAX?','It changes the filter context for a calculation, for example total sales for one region regardless of the page filter.'],
            ['mid','role','dashboards','A dashboard has 25 visuals on one page. How do you improve it?','Start from the decisions, keep the key numbers, group detail on drill pages, use consistent colours and clear titles.'],
            ['all','behavioural','communication','Tell me about a report you built that people actually used.','Who it was for, the decision it supported, how you gathered requirements and evidence of use.'],
            ['entry','technical','power bi','How do you connect Power BI to an Excel file and refresh it?','Get data, choose the file, clean in Power Query, load, then refresh. Mention file paths and gateway for scheduled refresh.'],
            ['senior','technical','dax','How do you write a year-to-date sales measure?','Use TOTALYTD or DATESYTD with a proper date table marked as the date table, and test against known totals.'],
            ['mid','technical','data visualization','When is a pie chart the wrong choice?','With many categories or close values. A sorted bar chart is easier to compare.'],
            ['all','role','kpi reporting','How do you choose which KPIs belong on an executive dashboard?','Tie each KPI to a decision and an owner, show target versus actual, keep the count small and review usage.'],
            ['entry','technical','power bi','What is a slicer and how do you use one well?','A visual filter for the reader. Use clear labels, limit choices and set sensible defaults.'],
            ['mid','technical','data modeling','Your model has a many-to-many relationship. What problems can that cause?','Ambiguous filters, double counting and slow visuals. Often fixed with a bridge table or a cleaner model.'],
            ['senior','role','stakeholder management','Two teams want different definitions of revenue in one report. What do you do?','Agree one definition with owners, document it in the model, and show alternatives as clearly named separate measures if needed.'],
            ['all','technical','power bi','How do you check a Power BI report is correct before publishing?','Reconcile totals to source, test filters and slicers, check totals rows, view as a reader and test on a phone size.'],
            ['entry','behavioural','communication','A manager says your chart is confusing. How do you respond?','Thank them, ask what decision they need, simplify the visual and confirm the new version answers it.'],
            ['mid','technical','dax','Explain row context and filter context in simple words.','Row context is the current row, like in a calculated column. Filter context is the set of filters acting on a measure.'],
            ['senior','technical','power bi','How do you manage row-level security for regional managers?','Roles with DAX filters on the region table, test with view as role, and manage membership through groups.'],
            ['all','role','business intelligence','Why do you want to work in business intelligence?','Connect your skills to decisions, give one proof point and show interest in the business, not only the tool.'],
        ],
        'digital-marketing' => [
            ['all','behavioural','communication','Tell me about yourself and your experience in digital marketing.','Background, channels you know, one result with numbers you can defend, why this role.'],
            ['entry','technical','digital marketing','What is the difference between SEO and paid search ads?','SEO earns organic visibility over time. Paid search buys clicks immediately. Both target search intent.'],
            ['entry','role','digital marketing','A small business has a tiny budget. Which channel do you start with and why?','Start where their customers already are, one channel done well, measure enquiries or sales, then expand.'],
            ['mid','technical','google analytics','Traffic is up but sales are flat. How do you investigate?','Check traffic quality by source, landing pages, conversion rate by device, tracking accuracy and offer or price changes.'],
            ['mid','role','digital marketing','How do you plan a one-month social media content calendar?','Audience, goals, content pillars, posting rhythm, one clear call to action, review performance weekly and adjust.'],
            ['all','behavioural','communication','Tell me about a campaign that did not work. What did you learn?','Own the result, show the numbers, name the cause you found and what you changed next time.'],
            ['entry','technical','digital marketing','What do CTR, CPC and conversion rate mean?','Click-through rate is clicks divided by impressions. Cost per click is spend divided by clicks. Conversion rate is conversions divided by clicks or visits.'],
            ['senior','role','stakeholder management','A client wants guaranteed sales from ads. How do you set expectations?','Explain what ads can and cannot control, agree realistic targets, show test budgets and report honestly.'],
            ['mid','technical','meta ads','How do you test two ad creatives fairly?','Same audience and budget split, one variable changed, enough spend for a signal, judge on cost per result not clicks alone.'],
            ['all','role','digital marketing','How do you write an ad headline that earns clicks honestly?','Speak to the reader problem, be specific, match the landing page promise and avoid claims you cannot prove.'],
            ['entry','technical','email marketing','What makes a good email subject line?','Clear, specific, honest about the content, short enough for phones and tested against a second version.'],
            ['mid','technical','google ads','Your Google Ads cost per click keeps rising. What do you check?','Search terms report, match types, quality score, landing page relevance, audience and bidding strategy.'],
            ['senior','technical','google analytics','How do you prove marketing is driving revenue, not just clicks?','Track conversions to revenue, use UTM tags consistently, compare periods carefully and report cost per acquisition against margin.'],
            ['all','behavioural','communication','Describe how you would explain a marketing report to a non-marketing manager.','Start with the business result, then the two or three numbers that matter, then what you will do next.'],
            ['entry','role','digital marketing','What would you post for a local bakery on Instagram this week?','Real products, people and process, opening hours, one offer with a clear action, and replies to every comment.'],
            ['mid','role','digital marketing','How do you grow an email list without buying addresses?','A useful free offer, clear signup forms, lead magnets tied to real value and permission-based collection only.'],
            ['senior','behavioural','stakeholder management','Tell me about a time you disagreed with a client about strategy.','Listen, bring evidence, propose a small test, agree how success will be judged and review together.'],
            ['all','role','digital marketing','Why should we hire you to run our marketing?','Match proof to their goals, show how you measure, and show you understand their customer.'],
        ],
        'customer-service' => [
            ['all','behavioural','communication','Tell me about yourself and why you want this customer service role.','Warm, clear story: experience helping people, one example, why this company.'],
            ['entry','role','communication','A customer is angry about a late delivery. What do you say first?','Apologise sincerely, listen without interrupting, confirm the facts, explain the fix and the timeline.'],
            ['all','behavioural','communication','Tell me about a difficult customer you helped. What happened?','Situation, what you did, how it ended and what you learned. Stay respectful about the customer.'],
            ['entry','role','communication','You do not know the answer to a customer question. What do you do?','Be honest, find the answer or the right person, give a time frame and follow up.'],
            ['mid','role','communication','A customer asks for a refund outside the policy. How do you handle it?','Listen, explain the policy kindly, offer what you can do, escalate when the case deserves it.'],
            ['all','behavioural','communication','Describe a time you went beyond what was asked for a customer.','Specific example, the need you noticed, your action and the result.'],
            ['entry','technical','communication','How do you keep accurate notes during a busy shift?','Write key facts right after each contact, use the system fields properly and flag follow-ups clearly.'],
            ['mid','role','stakeholder management','Your queue is full and a colleague needs help. How do you balance both?','Triage by urgency, communicate wait times honestly, help briefly or hand over cleanly.'],
            ['senior','role','stakeholder management','How would you train a new team member in their first week?','Shadow first, small tasks with feedback, product basics, tone examples and a buddy for questions.'],
            ['all','behavioural','communication','Tell me about feedback you received and how you used it.','Show you listened, changed something specific and improved. No defensiveness.'],
            ['entry','role','communication','How do you greet a customer who seems rushed?','Be warm and efficient, ask what they need, keep it short and confirm they have everything.'],
            ['mid','technical','communication','A customer says the website charged them twice. Walk me through your steps.','Verify identity, check both charges, explain pending versus settled, refund or escalate with a reference number.'],
            ['all','role','communication','What does good customer service mean to you?','The customer feels heard, gets a clear answer and leaves trusting the company. Give a short example.'],
            ['entry','behavioural','communication','How do you stay calm when someone raises their voice at you?','Slow down, lower your own voice, focus on the problem, set a polite boundary if needed.'],
            ['mid','role','communication','How do you handle a customer who keeps changing their request?','Summarise what they need, confirm the final version in writing and set clear next steps.'],
            ['senior','behavioural','stakeholder management','Tell me about a process you improved for customers.','The pain point, your change, measured result such as fewer repeat contacts.'],
            ['all','role','communication','Why do you want to work for our company?','Show you know what they do, connect it to your strengths and keep it genuine.'],
            ['entry','role','communication','A customer speaks a language you do not understand well. What do you do?','Stay patient, use simple words, offer translation help or a colleague, and confirm understanding.'],
        ],
        'general' => [
            ['all','behavioural','communication','Tell me about yourself.','Present, past, future in about two minutes: who you are, proof of your strengths, why this role.'],
            ['all','role','communication','Why do you want this job?','Connect the role and company to your skills and goals. Be specific about them, not generic.'],
            ['all','behavioural','communication','What is your greatest strength, and how have you used it at work?','Name the strength, give one real example and the result it produced.'],
            ['all','behavioural','communication','What is a weakness you are working on?','A real but manageable weakness, the steps you take and evidence of progress.'],
            ['entry','behavioural','communication','Tell me about a time you worked well in a team.','Your role, how you helped the team, the result. Credit others honestly.'],
            ['mid','behavioural','stakeholder management','Describe a conflict at work and how you resolved it.','Focus on the issue not the person, listen, agree a way forward and follow through.'],
            ['all','role','communication','Where do you see yourself in three years?','Growth that fits this role and company, skills you plan to build, realistic steps.'],
            ['entry','role','communication','Why should we hire you over other candidates?','Match your proof to their needs without putting others down.'],
            ['mid','behavioural','communication','Tell me about a time you had to learn something quickly.','What you learned, how you approached it, how fast you became useful.'],
            ['all','behavioural','communication','Describe a time you missed a deadline. What did you do?','Own it, communicate early, recover the work and change your system.'],
            ['senior','behavioural','stakeholder management','Tell me about a decision you made with incomplete information.','What you knew, the risk you weighed, the decision and how you reviewed it after.'],
            ['all','role','communication','How do you organise your work when everything feels urgent?','Prioritise by impact and deadline, communicate trade-offs, focus in blocks and review daily.'],
            ['entry','behavioural','communication','Tell me about a time you helped a colleague who was struggling.','What you noticed, how you helped and the outcome for them and the team.'],
            ['mid','role','communication','What would your previous manager say about you?','Honest, specific and consistent with your examples. Mention one growth area if asked.'],
            ['all','behavioural','communication','Describe your proudest professional achievement.','The challenge, your actions and a measurable or visible result.'],
            ['senior','role','stakeholder management','How do you give difficult feedback to a team member?','Private, specific, kind and clear, with support and a follow-up plan.'],
            ['all','role','communication','Do you have any questions for us?','Ask about the team, success in the first 90 days and the biggest challenge in the role.'],
            ['entry','role','communication','What do you know about our company?','What they do, who they serve, one recent thing you noticed and why it interests you.'],
        ],
        'business-analyst' => [
            ['all','behavioural','communication','Tell me about yourself and why you are interested in business analysis.','Connect your background to analysing problems and improving processes, using a real example. End with what you want to do in this kind of role.'],
            ['entry','behavioural','communication','Tell me about a time you had to explain a complex idea to someone without a technical background.','Use a real example and explain how you simplified the idea without losing accuracy. Mention how you checked that the person understood.'],
            ['mid','behavioural','stakeholder management','Tell me about a time stakeholders disagreed about what a project should deliver.','Describe how you listened to each side, clarified the business goal, and helped reach a documented decision. Give a real example and the outcome.'],
            ['senior','behavioural','stakeholder management','Tell me about a time you had to challenge a senior leader on a requirement or priority.','Show respect, evidence, and a clear recommendation with options and trade-offs. Explain how you kept trust while protecting the business outcome.'],
            ['all','behavioural','communication','How do you handle feedback when a stakeholder says your analysis missed the point?','Show that you listen first, ask clarifying questions, and revise based on evidence. Give a real example if you have one and say what you changed.'],
            ['entry','technical','requirements gathering','What is the difference between a business requirement and a functional requirement?','Explain that business requirements state the outcome needed, while functional requirements describe what the system or process must do. Give a simple example of each.'],
            ['entry','technical','excel','How would you use Excel to clean and summarise a messy list of customer orders?','Mention checking duplicates, blanks, and formats, then using filters, pivot tables, or formulas to summarise. Explain how you would verify totals before sharing.'],
            ['mid','technical','sql','How would you use SQL to find customers who placed orders in the last 90 days but not in the previous 90 days?','Describe joining or filtering by date, grouping by customer, and comparing the two periods. Mention checking for duplicates and defining the date boundary clearly.'],
            ['mid','technical','data analysis','A report shows sales fell by 15 percent last month. How would you investigate before reporting a cause?','Break the change down by product, region, channel, and time, and check for data errors. Separate facts from possible causes and state what still needs confirmation.'],
            ['senior','technical','requirements gathering','How do you trace requirements from business goals through to testing and release?','Describe linking each requirement to a goal, acceptance criteria, test cases, and change decisions. Explain how traceability helps manage scope and prove delivery.'],
            ['senior','technical','process mapping','How would you redesign a slow approval process without adding risk or cost?','Map the current process, measure delays and handoffs, and remove duplicate steps while keeping controls. Pilot the change and compare results with a baseline.'],
            ['all','technical','agile','What is a user story, and what makes one ready for a development team?','Explain the user, need, and benefit format, plus clear acceptance criteria and priority. Mention that it should be small enough to test and discuss with the team.'],
            ['entry','role','requirements gathering','A manager asks for a new dashboard but cannot say what decisions it will support. What do you do first?','Ask about the decision, audience, measures, and current pain points before designing anything. Agree on a small first version and how success will be judged.'],
            ['mid','role','stakeholder management','Two departments want the same report built in different ways. How do you move forward?','Clarify the shared business question, compare definitions, and propose one agreed version with documented exceptions. Get sign-off before building.'],
            ['senior','role','project management','A project is halfway done and the sponsor wants a major new feature added. How do you respond?','Assess impact on time, cost, risk, and benefits, then present options including deferring the feature. Record the decision and update the plan and requirements.'],
            ['all','role','communication','How do you run a requirements workshop with people who rarely speak up?','Set a clear agenda, use structured questions and small groups, and capture decisions visibly. Follow up in writing so quieter participants can add comments.'],
            ['mid','role','data analysis','Users say a new system is slower, but the data shows average task time improved. How do you handle this?','Check the data by user group and task, then observe real users to find where friction remains. Report both the measured result and the user experience honestly.'],
            ['all','behavioural','communication','Why should we hire you for this business analyst role?','Link your strongest real skills and examples to the needs in the job description. Close with how you would add value in the first few months.'],
        ],
        'software-developer' => [
            ['all','behavioural','communication','Tell me about yourself and the kind of software you enjoy building.','Summarise your experience, main technologies, and a real project you are proud of. Connect your interests to the work this team does.'],
            ['entry','behavioural','communication','Tell me about a time you got stuck on a coding problem. What did you do?','Explain how you broke the problem down, read documentation, tested small pieces, and asked for help with clear context. Give a real example and what you learned.'],
            ['mid','behavioural','communication','Tell me about a time you disagreed with a teammate about a technical approach.','Describe the options, the evidence you compared, and how the team decided. Show respect for the other view and focus on the user and maintainability.'],
            ['senior','behavioural','technical leadership','Tell me about a time you led a technical decision that affected several teams.','Explain the problem, options considered, risks, and how you gathered input and documented the decision. Mention how you supported teams during adoption.'],
            ['all','behavioural','communication','How do you respond when a code review points out a serious flaw in your work?','Show that you take feedback professionally, understand the concern, and fix or discuss it with evidence. Give a real example if you have one.'],
            ['entry','technical','debugging','A web page works on your computer but fails for users. How do you start debugging?','Reproduce the issue, check logs and error messages, and compare environments and recent changes. Narrow the cause with small tests before changing code.'],
            ['entry','technical','python','What is the difference between a list and a dictionary in Python, and when would you use each?','Explain ordered items versus key and value pairs, with a practical example of each. Mention lookup speed and readability where relevant.'],
            ['mid','technical','sql','How would you find and fix a slow database query in a production application?','Measure first with query plans and logs, then check indexes, joins, and data volume. Test the fix safely and monitor after release.'],
            ['mid','technical','testing','How do you decide what to cover with automated tests for a new feature?','Prioritise core user flows, edge cases, and areas likely to break. Explain the balance between unit, integration, and end-to-end tests.'],
            ['senior','technical','system design','How would you design a system that sends appointment reminders to 100000 users a day?','Cover scheduling, queues, retries, failure handling, and avoiding duplicate messages. Discuss monitoring, cost, and how the design scales.'],
            ['senior','technical','security','What are the most important security checks you build into a web application?','Mention input validation, authentication, authorisation, secure password storage, and protection against common attacks. Explain testing and keeping dependencies updated.'],
            ['all','technical','git','How do you use Git when working on a feature with a team?','Describe branching, small commits with clear messages, pull requests, and resolving conflicts carefully. Mention keeping your branch updated with the main branch.'],
            ['entry','role','debugging','You inherit code with no documentation and a bug report due tomorrow. How do you proceed?','Reproduce the bug, read the related code and tests, and make the smallest safe fix. Document what you learn and flag risks to your lead early.'],
            ['mid','role','project management','A feature will take twice as long as estimated. When and how do you tell your manager?','Raise it as soon as you have evidence, explain the cause, and offer options such as reducing scope. Give a revised estimate with the remaining risks.'],
            ['senior','role','technical leadership','Your team keeps shipping bugs in the same area of the product. What do you change?','Look for patterns in incidents, improve tests and reviews in that area, and address root causes like unclear requirements. Track whether defect rates actually fall.'],
            ['all','role','communication','How do you explain a technical delay to a non-technical manager?','State the impact, cause in plain language, and options with dates. Avoid jargon and be honest about uncertainty in the new estimate.'],
            ['mid','role','agile','During a sprint, a product manager asks you to add urgent work. How do you handle it?','Clarify urgency and impact, check what must move out, and agree the trade-off with the team. Update the board so the change is visible to everyone.'],
            ['all','behavioural','communication','Why should we hire you for this software developer role?','Match your real projects and skills to the job description, with specific examples. Close with how you would contribute and keep learning on this team.'],
        ],
        'it-support' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in IT support.','Connect your background to helping people solve technology problems, with a real example. Mention the kinds of users and systems you have supported.'],
            ['entry','behavioural','customer service','Tell me about a time you helped someone who was frustrated with technology.','Show patience, clear questions, and plain language without blaming the user. Explain how you confirmed the problem was solved.'],
            ['mid','behavioural','communication','Tell me about a time you had more tickets than you could finish in a day.','Explain how you prioritised by impact and urgency, communicated delays, and escalated where needed. Give a real example and the result.'],
            ['senior','behavioural','technical leadership','Tell me about a time you improved a support process for your whole team.','Describe the problem, the change you proposed, and how you measured whether it helped. Mention training or documentation you created for others.'],
            ['all','behavioural','customer service','How do you handle a user who insists the problem is urgent but will not provide details?','Stay calm, ask focused questions, and explain what information you need and why. Set a clear next step and timeframe, and document the ticket.'],
            ['entry','technical','troubleshooting','A user says their computer will not turn on. What do you check first?','Start with power, cables, battery, and any lights or sounds, then try a known good outlet. Ask what changed recently and record each step.'],
            ['entry','technical','troubleshooting','How do you troubleshoot a printer that shows as offline for one user?','Check power and connection, the print queue, and whether others can print. Restart services or reinstall the driver only after basic checks.'],
            ['mid','technical','networking','Several users on one floor lose internet access at the same time. How do you investigate?','Check scope first, then switches, access points, and recent changes, and escalate to network staff with clear findings. Keep users updated while you work.'],
            ['mid','technical','windows support','A laptop is very slow after login. How do you find the cause?','Check startup programs, disk and memory use, updates, and malware scans. Compare with a normal device and change one thing at a time.'],
            ['senior','technical','security','You suspect a user account has been compromised. What steps do you take?','Follow company policy, disable or secure the account, force a password reset, and check recent sign-ins. Escalate to security staff and document everything.'],
            ['senior','technical','systems administration','How would you plan a Windows update rollout for 200 staff without disrupting work?','Pilot with a small group, schedule outside peak hours, communicate clearly, and prepare a rollback plan. Track failures and follow up by department.'],
            ['all','technical','troubleshooting','What information do you collect before escalating a ticket to a specialist team?','Include user impact, error messages, steps already tried, device details, and when the problem started. Attach screenshots or logs where policy allows.'],
            ['entry','role','customer service','A senior manager asks you to skip the ticket queue for a minor issue. What do you do?','Be polite, explain the priority process, and offer the fastest fair option. If policy allows an exception, get approval and still log the ticket.'],
            ['mid','role','communication','A fix you applied yesterday did not work and the user is upset. How do you respond?','Apologise, review what was tried, and explain the next steps and timeline. Escalate if needed and follow up until the user confirms resolution.'],
            ['senior','role','project management','Your company is moving to a new help desk system. How do you help the team transition?','Plan training, migrate open tickets carefully, and run both systems briefly if needed. Gather feedback and fix common issues with guides and FAQs.'],
            ['all','role','communication','How do you explain a technical fix to a user with low technical confidence?','Use plain words, one step at a time, and check understanding as you go. Leave short written steps so the user can repeat the fix later.'],
            ['mid','role','security','A user asks you to share their password with a colleague who is covering for them. What do you do?','Decline politely, explain the security risk, and offer approved options such as delegated access or a temporary account. Follow company policy and log the request.'],
            ['all','behavioural','communication','Why should we hire you for this IT support role?','Link your real support experience, patience, and troubleshooting method to this job description. Close with how you would help users from your first week.'],
        ],
        'cybersecurity' => [
            ['all','behavioural','communication','Tell me about yourself and why you are interested in cybersecurity.','Connect your background to protecting systems and users, using a real example from work, study, or a lab. Keep the focus on defensive and ethical practice.'],
            ['entry','behavioural','communication','Tell me about a time you noticed something that looked like a security risk. What did you do?','Describe what you observed, how you verified it without taking unauthorised action, and who you reported it to. Give a real example where possible.'],
            ['mid','behavioural','stakeholder management','Tell me about a time you had to explain a security risk to a non-technical manager.','Explain the business impact in plain language, the likelihood, and your recommended action with costs. Mention how the decision was recorded.'],
            ['senior','behavioural','technical leadership','Tell me about a time you led the response to a security incident.','Cover detection, containment, communication, and lessons learned, within your authorised role. Emphasise calm coordination and honest reporting to stakeholders.'],
            ['all','behavioural','ethics','What would you do if a colleague asked you to access a system you are not authorised to use?','Refuse, explain the legal and policy risk, and offer the approved route for access. Report the request through proper channels if policy requires it.'],
            ['entry','technical','network security','What is the difference between a firewall and antivirus software?','Explain that a firewall controls network traffic while antivirus detects and removes malicious software on a device. Give a simple example of each in use.'],
            ['entry','technical','security awareness','How can staff recognise a phishing email?','Mention unexpected requests, pressure to act fast, suspicious sender addresses and links, and unusual attachments. Advise reporting through official channels instead of replying.'],
            ['mid','technical','incident response','You see repeated failed login attempts on an admin account. How do you respond?','Verify the activity in logs, check whether any attempt succeeded, and apply policy controls such as lockout or extra verification. Escalate and document your findings.'],
            ['mid','technical','vulnerability management','How do you prioritise which vulnerabilities to patch first?','Weigh severity, whether exploits exist, exposure to the internet, and business importance of the system. Schedule testing and communicate maintenance windows.'],
            ['senior','technical','security architecture','How would you design access control for a company moving staff to remote work?','Cover least privilege, multi-factor authentication, device checks, and regular access reviews. Explain monitoring and how access is removed when people leave.'],
            ['senior','technical','risk management','How do you present security risk to executives who want a simple answer?','Use business impact, likelihood, and options with costs, and state residual risk clearly. Avoid overstating certainty and record the decision owners accept.'],
            ['all','technical','network security','What does multi-factor authentication protect against, and what are its limits?','Explain that it blocks many password-only attacks but can still be bypassed by phishing or session theft. Mention user training and strong recovery processes.'],
            ['entry','role','security awareness','A staff member clicked a suspicious link and tells you an hour later. What do you do?','Thank them for reporting, follow incident policy, and help isolate the device and reset credentials as directed. Record times and actions for the security team.'],
            ['mid','role','incident response','During an incident, a manager pressures you to restore a system before investigation is complete. How do you respond?','Explain the risk of losing evidence and reintroducing the threat, and offer a safe partial restoration option. Escalate through the incident lead if needed.'],
            ['senior','role','risk management','A business team wants to launch a product with a known security weakness. How do you handle it?','Document the risk, propose fixes or compensating controls with timelines, and require formal risk acceptance by an authorised owner. Revisit the decision after launch.'],
            ['all','role','communication','How do you keep security training useful for busy staff who ignore long policies?','Use short, realistic examples tied to their daily work and clear reporting steps. Measure completion and phishing report rates, then adjust the content.'],
            ['mid','role','compliance','An auditor asks for evidence that access reviews happen quarterly. How do you prepare?','Gather dated review records, approvals, and evidence that excess access was removed. Be honest about gaps and show the plan and owner for fixing them.'],
            ['all','behavioural','communication','Why should we hire you for this cybersecurity role?','Match your real skills, lab practice, and experience to the job description without claiming credentials you do not hold. Close with your ethical approach and how you keep learning.'],
        ],
        'ai-machine-learning' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in AI and machine learning.','Connect your background to building useful models or AI products, with a real project example. Mention the problems you most want to solve.'],
            ['entry','behavioural','communication','Tell me about a time a model or analysis you built gave poor results.','Explain how you investigated data, features, and evaluation before changing the model. Give a real example and what you learned from the failure.'],
            ['mid','behavioural','stakeholder management','Tell me about a time a stakeholder expected more from AI than was realistic.','Describe how you explained limits with evidence, agreed a measurable goal, and proposed a simpler first version. Mention the outcome and trust gained.'],
            ['senior','behavioural','technical leadership','Tell me about a time you set the technical direction for an AI project with unclear requirements.','Cover how you framed the business problem, tested feasibility quickly, and set evaluation criteria. Explain how you communicated risks and milestones.'],
            ['all','behavioural','ethics','How do you think about fairness and bias when building a model that affects people?','Check data representation, test outcomes across groups, and involve affected users where possible. Document limits and provide a human review path for high-impact decisions.'],
            ['entry','technical','machine learning','What is the difference between supervised and unsupervised learning? Give an example of each.','Explain labelled data for prediction versus finding patterns without labels. Use simple examples such as spam detection and customer grouping.'],
            ['entry','technical','python','How would you clean a dataset with missing values and duplicate rows in Python?','Describe inspecting the data first, then choosing removal or filling based on meaning, not habit. Mention documenting choices and checking row counts after cleaning.'],
            ['mid','technical','machine learning','Your model scores 99 percent accuracy but the business says it is useless. What might be wrong?','Check class imbalance, data leakage, and whether the metric matches the business cost of errors. Review performance on recent, real-world data.'],
            ['mid','technical','data analysis','How do you split data for training and testing when records are ordered by time?','Use a time-based split so the test set reflects future data and avoids leakage. Explain why random splits can overstate performance in this case.'],
            ['senior','technical','machine learning','How would you monitor a deployed model and decide when to retrain it?','Track input drift, prediction quality, latency, and business outcomes with alerts. Set retraining triggers based on measured decline, not a fixed guess.'],
            ['senior','technical','system design','How would you design an AI support assistant that answers from company documents?','Cover document indexing, retrieval, answer grounding, access control, and evaluation with real questions. Include fallback to human support and logging for review.'],
            ['all','technical','machine learning','What is overfitting, and how do you reduce it?','Explain memorising training data instead of learning general patterns. Mention more data, simpler models, regularisation, and validation on unseen data.'],
            ['entry','role','data analysis','A manager asks for a model but the data is small and messy. What do you propose first?','Assess data quality, suggest a simple baseline or rule-based start, and define what data to collect. Set honest expectations about accuracy and timeline.'],
            ['mid','role','communication','Your model performs well overall but poorly for one customer group. How do you report this?','Present the breakdown clearly, explain possible causes, and recommend fixes or limits on use. Do not hide the gap behind the overall score.'],
            ['senior','role','project management','Leadership wants an AI feature live in one month, but evaluation will take longer. How do you respond?','Propose a limited pilot with human review, clear success measures, and a rollback plan. State the risks of skipping evaluation in business terms.'],
            ['all','role','communication','How do you explain a model prediction to a user who does not trust it?','Give the main factors in plain language, show confidence limits, and offer a way to challenge the result. Avoid claiming the model is certain when it is not.'],
            ['mid','role','machine learning','A chatbot gives confident but wrong answers about company policy. How do you fix it?','Ground answers in approved documents, add source citations, and refuse or escalate when evidence is weak. Test with real staff questions before relaunch.'],
            ['all','behavioural','communication','Why should we hire you for this AI and machine learning role?','Match your real projects, tools, and results to the job description without inventing metrics. Close with how you would deliver value and keep models trustworthy.'],
        ],
        'project-manager' => [
            ['all','behavioural','communication','Tell me about yourself and the kinds of projects you have managed.','Summarise your experience, project sizes, and a real example with its outcome. Connect your strengths to the needs of this organisation.'],
            ['entry','behavioural','communication','Tell me about a time you had to organise a task with a tight deadline.','Explain how you broke the work into steps, set priorities, and kept people informed. Give a real example from work, study, or volunteering.'],
            ['mid','behavioural','stakeholder management','Tell me about a time a project fell behind schedule. How did you recover?','Describe how you found the cause, re-planned with the team, and communicated options to stakeholders. Mention what changed to prevent a repeat.'],
            ['senior','behavioural','stakeholder management','Tell me about a time you managed a project with conflicting executive priorities.','Show how you clarified goals, presented trade-offs with data, and secured a documented decision. Explain how you kept delivery teams focused.'],
            ['all','behavioural','communication','How do you handle a team member who repeatedly misses commitments?','Address it early and privately, explore causes, agree clear actions and check-ins, and escalate fairly if needed. Give a real example if you have one.'],
            ['entry','technical','project management','What is the difference between a project plan and a project schedule?','Explain that the plan covers scope, resources, risks, and governance, while the schedule shows tasks, owners, and dates. Give a brief example of each.'],
            ['entry','technical','excel','How would you use Excel to track tasks, owners, and deadlines for a small project?','Describe a simple tracker with status, due dates, and conditional formatting for overdue items. Mention updating it in team meetings and keeping one shared version.'],
            ['mid','technical','risk management','How do you build and maintain a risk register for a project?','Record each risk with cause, impact, likelihood, owner, and response plan. Review it regularly and escalate risks that threaten dates or budget.'],
            ['mid','technical','agile','How do you run a sprint planning session that ends with a realistic commitment?','Review priorities and team capacity, break work into testable items, and confirm dependencies. Leave with a clear sprint goal and agreed scope.'],
            ['senior','technical','project management','How do you forecast whether a large programme will finish on time and on budget?','Use earned value or milestone trends, critical path analysis, and team forecasts with confidence ranges. Report variance early with recovery options.'],
            ['senior','technical','stakeholder management','How do you design governance for a project with many departments and vendors?','Define decision rights, meeting cadence, escalation paths, and reporting that each audience actually uses. Keep governance light enough to support delivery.'],
            ['all','technical','agile','What is the difference between Agile and Waterfall, and when would you choose each?','Compare iterative delivery with fixed sequential phases, using scope certainty and feedback needs as deciding factors. Give an example project for each approach.'],
            ['entry','role','communication','A stakeholder asks for a status update but the team has not reported progress. What do you do?','Check with task owners quickly, give an honest update with what is confirmed, and set a regular reporting rhythm. Never invent progress figures.'],
            ['mid','role','project management','Midway through a project, the budget is cut by 20 percent. How do you respond?','Re-prioritise scope with the sponsor, protect the core outcome, and revise the plan and risks. Communicate what will not be delivered and why.'],
            ['senior','role','stakeholder management','Two senior sponsors give your team opposite instructions. How do you resolve it?','Pause conflicting work where possible, bring both sponsors together with impact data, and record one agreed direction. Protect the team from mixed messages.'],
            ['all','role','communication','How do you run a project meeting that finishes on time with clear actions?','Share an agenda in advance, focus on decisions and blockers, and record owners and dates. Send a short summary the same day.'],
            ['mid','role','risk management','A key supplier warns of a three-week delay. What are your first steps?','Confirm the cause and firm dates, assess impact on the critical path, and explore alternatives or re-sequencing. Update stakeholders with options before the delay hits.'],
            ['all','behavioural','communication','Why should we hire you for this project manager role?','Link your real project examples, delivery record, and stakeholder skills to this job description. Close with how you would build trust and momentum in the first 90 days.'],
        ],
        'product-manager' => [
            ['all','behavioural','communication','Tell me about yourself and why product management fits your background?','A strong answer links past work to customer problems, clear communication, and real outcomes without inventing titles or numbers. It ends with why this role and this company interest you.'],
            ['entry','technical','user research','How would you learn what users need before building a new feature?','A strong answer covers talking to users, reviewing support requests and usage data, grouping the problems found, and checking assumptions with a small test before a full build.'],
            ['mid','role','product strategy','A key customer asks for a feature that conflicts with your roadmap. What do you do?','A strong answer starts by clarifying the problem and its impact, then compares it with company goals and other users. It explains the tradeoff clearly and offers a workaround or a later review date.'],
            ['senior','behavioural','stakeholder management','Tell me about a time you aligned teams that disagreed on priorities.','A strong answer names the shared goal, the evidence used, the options considered, and who made the final decision. It also shows clear follow up so every team knew the plan.'],
            ['all','technical','data analysis','Which product metrics would you check to see if a feature is working?','A strong answer includes adoption, repeat use, task success, support issues, and the business result. It compares results before and after launch and looks at different user groups.'],
            ['entry','role','prioritization','You have ten feature requests and time for two. How do you choose?','A strong answer weighs user impact, effort, risk, company goals, and dependencies. It also explains what will not be built and why, so stakeholders hear the reasoning.'],
            ['mid','behavioural','communication','Tell me about a time you gave stakeholders bad news about a delay.','A strong answer shows early warning, clear facts, the impact on users and plans, and the options available. It includes a recovery plan and regular updates until delivery.'],
            ['senior','technical','product strategy','How would you decide whether to enter a new market segment?','A strong answer checks customer need, market size from named sources, competition, fit with current strengths, costs, and risks. It proposes a small pilot with success measures agreed in advance.'],
            ['all','role','user research','A user says the product is confusing but cannot explain why. How do you investigate?','A strong answer asks the user to show the task step by step and notes where friction happens. It checks similar reports from other users and tests a fix with real people.'],
            ['entry','behavioural','teamwork','Tell me about working with engineers or designers on a difficult problem.','A strong answer explains your role, how you listened to other views, and how the team agreed on shared facts. It ends with the result and one lesson you kept.'],
            ['mid','technical','experimentation','How would you design a simple A B test for a signup page?','A strong answer changes one thing at a time, names the main metric, allows enough users and time, and watches for harm. It sets the decision rule before the test starts.'],
            ['senior','role','negotiation','Sales wants a custom feature for one large client, but engineering says it will slow the core product. How do you decide?','A strong answer checks the contract, the value to that client, reuse for other customers, and long term maintenance cost. It explores alternatives and escalates with clear options if needed.'],
            ['all','behavioural','communication','Tell me about a time user feedback changed your mind.','A strong answer gives a real example, the evidence that persuaded you, and what changed in the product. It shows humility and respect for users.'],
            ['entry','technical','project management','How do you write a clear user story and acceptance criteria?','A strong answer names the user, the goal, and the benefit in plain language. The criteria are testable and cover edge cases, errors, and what success looks like.'],
            ['mid','role','product strategy','Usage is growing but revenue is flat. What would you investigate first?','A strong answer checks the funnel, pricing, who uses versus who pays, and where users find value. It also talks to customers before jumping to a solution.'],
            ['senior','behavioural','leadership','Tell me about a product decision that failed and what you changed after.','A strong answer takes ownership, names the signals that were missed, and explains the customer impact. It shows the corrective action and the new guardrail that prevents a repeat.'],
            ['all','technical','presentation','How would you present a roadmap to leaders who have limited time?','A strong answer leads with the goal, the customer problem, the choices, and the evidence. It states risks plainly and ends with the exact decision needed.'],
            ['all','role','communication','Why should we hire you for this product manager role?','A strong answer matches your proven strengths to the needs of the role, with honest examples. It shows customer focus, collaboration, and a clear learning plan for the first weeks.'],
        ],
        'sales' => [
            ['all','behavioural','communication','Tell me about yourself and why sales fits your background?','A strong answer links past work to helping customers, clear communication, and steady follow up. It avoids invented results and ends with why this company and product interest you.'],
            ['entry','technical','crm','How would you keep customer records accurate in a CRM system?','A strong answer updates the record after each contact with facts, the next step, and a date. It checks for duplicates and avoids writing guesses as if they were facts.'],
            ['mid','role','negotiation','A customer says your price is too high. How do you respond?','A strong answer asks what they are comparing with and what budget and value they expect. It offers scope options honestly, avoids false discounts, and agrees a clear next step.'],
            ['senior','behavioural','leadership','Tell me about a time you helped a teammate improve results.','A strong answer describes what you observed, the approach you shared, and how you practised together. It gives credit to the teammate and notes what improved.'],
            ['all','technical','product knowledge','How do you learn a new product well enough to sell it honestly?','A strong answer includes using the product, reading the guides, and asking experts about limits. It prepares for common questions and never claims features that are not present.'],
            ['entry','role','prospecting','How would you find and contact new potential customers without spamming people?','A strong answer defines a good fit first, researches each prospect, and sends a relevant message. It respects opt out requests and tracks replies carefully.'],
            ['mid','behavioural','communication','Tell me about a difficult customer conversation and how you handled it.','A strong answer shows calm listening, clear facts, and fair options within policy. It ends with follow up and what you learned from the conversation.'],
            ['senior','technical','data analysis','How do you use pipeline data to decide where to spend your time?','A strong answer looks at deal stage, age, value, realistic close dates, and recent activity. It removes stale deals so the forecast stays honest.'],
            ['all','role','customer care','A customer is unhappy after buying. What do you do?','A strong answer listens first, takes ownership of follow up, and involves support with a clear timeline. It checks that the problem is resolved and records the lesson.'],
            ['entry','behavioural','honesty','Tell me about a time you corrected a mistake with a customer, a payment, or cash handling.','A strong answer shows quick disclosure, a corrected record, and any refund or fix done through the approved process. It explains how you prevented the same mistake again.'],
            ['mid','technical','presentation','How would you prepare a short product demo for a busy manager?','A strong answer starts from the manager problem, shows a few relevant benefits, and uses real proof. It leaves time for questions and ends with a clear next step.'],
            ['senior','role','negotiation','A large deal needs approval from several people. How do you move it forward?','A strong answer maps the decision makers and their concerns, finds a champion inside the account, and shares a written summary. It agrees a timeline and names the risks openly.'],
            ['all','behavioural','resilience','Tell me about a target or goal you missed and what you did next.','A strong answer reviews activity quality, pipeline health, and skills honestly. It shows a concrete plan that followed, without blaming customers or teammates.'],
            ['entry','technical','excel','How would you track daily calls, meetings, and follow ups in a spreadsheet?','A strong answer uses clear columns for contact, date, outcome, and next step, with filters to find overdue items. It keeps a backup and records only the customer data that is needed.'],
            ['mid','role','prospecting','A lead has not replied after two messages. What is your next step?','A strong answer checks that the message is still relevant and offers new value, not pressure. It may use another allowed channel, then closes politely and stops if the person opts out.'],
            ['senior','behavioural','honesty','Tell me about a time you refused to make a claim you could not support.','A strong answer explains the limit clearly, offers proof of what is true, and suggests an honest alternative. It shows protecting customer trust over a quick sale.'],
            ['all','technical','sales process','What makes a sales forecast realistic?','A strong answer bases each deal on evidence such as the decision maker, budget, timeline, and agreed next step. It updates the forecast when facts change, including bad news.'],
            ['all','role','communication','Why should we hire you for this sales role?','A strong answer matches proven strengths to the customers and product in this role, with honest examples. It shows steady activity, honest selling, and a plan for the first weeks.'],
        ],
        'retail-store-associate' => [
            ['all','behavioural','communication','Tell me about yourself and why retail work fits you?','A strong answer links past experience to helping customers, staying calm when busy, and being reliable. It ends with why this store and this role interest you.'],
            ['entry','technical','pos systems','How would you handle a price that scans differently from the shelf label?','A strong answer pauses the sale, checks the label and product code, and asks a supervisor if policy requires it. It explains the delay politely and never overrides a price without approval.'],
            ['mid','role','customer care','A customer is angry about a long queue. What do you do?','A strong answer acknowledges the wait, explains what is happening, and calls for help or opens another till if trained and authorized. It keeps the queue fair for everyone.'],
            ['senior','behavioural','teamwork','Tell me about helping train or support a new store colleague.','A strong answer shows the steps you demonstrated, supervised practice, and kind feedback. It checks understanding and encourages questions rather than leaving the person alone too soon.'],
            ['all','technical','inventory','How do you check whether an item is in stock for a customer?','A strong answer checks the shelf, the stock system, and the back room if allowed. It offers similar options and is honest about timing instead of guessing.'],
            ['entry','role','cash handling','What do you do if a customer says they gave you a larger bill than you recorded?','A strong answer stays calm, keeps the till closed, and calls a supervisor to follow the count and camera policy. It never accuses the customer or hands over cash without a check.'],
            ['mid','behavioural','communication','Tell me about a time you calmed an upset customer.','A strong answer shows listening without interrupting, empathy, clear facts, and options within store policy. It ends with the outcome and what you learned.'],
            ['senior','technical','inventory','How would you reduce stock loss in your section?','A strong answer covers accurate counts, secure handling of high value items, tidy displays, and reporting damage or theft signs. It includes careful checks when stock arrives.'],
            ['all','role','customer care','A customer cannot find the size or colour they want. How do you help?','A strong answer asks about the need, checks stock and other store or online options if available, and suggests close alternatives. It makes no promise that cannot be kept.'],
            ['entry','behavioural','honesty','Tell me about finding money or a valuable item in the store.','A strong answer hands the item to a supervisor, records where and when it was found, and follows lost property policy. It makes clear the item is never kept.'],
            ['mid','technical','pos systems','The card machine stops working during a busy period. What steps do you take?','A strong answer informs the queue, tries only approved checks, and offers cash payment if policy allows. It calls a supervisor or support and never writes down customer card numbers.'],
            ['senior','role','scheduling','Two colleagues call in sick on a busy Saturday. How would you help reorganize the shift?','A strong answer protects safety, tills, and key sections first, and keeps breaks in the plan. It checks the plan with the manager and tells the team about changes clearly.'],
            ['all','behavioural','teamwork','Tell me about a busy shift where teamwork mattered.','A strong answer explains your role, how the team communicated, and how you helped others. It ends with the result for customers and one lesson.'],
            ['entry','technical','inventory','How do you receive and label new stock correctly?','A strong answer checks the delivery note, counts items, looks for damage, and applies correct price labels. It reports any mismatch before the stock goes on sale.'],
            ['mid','role','customer care','A customer wants a refund without a receipt. What do you do?','A strong answer listens, checks store policy and any proof of payment, and involves a supervisor when needed. It explains the available options kindly and clearly.'],
            ['senior','behavioural','leadership','Tell me about a time you noticed a safety or theft risk and acted.','A strong answer describes what you observed and how you informed a supervisor or security without putting anyone in danger. It records facts rather than accusations.'],
            ['all','technical','product knowledge','How do you learn product locations and promotions quickly?','A strong answer includes walking the sections, making notes, asking experienced colleagues, and checking promotion dates. It verifies prices before quoting them to customers.'],
            ['all','role','communication','Why should we hire you for this retail store associate role?','A strong answer matches proven strengths to customer care, honesty with cash, and reliability on shift. It shows willingness to learn store systems and support the team.'],
        ],
        'warehouse-logistics' => [
            ['all','behavioural','communication','Tell me about yourself and why warehouse and logistics work fits you?','A strong answer links past experience to accuracy, physical work done safely, and reliability. It ends with why this company and this role interest you.'],
            ['entry','technical','inventory systems','How do you scan and record items so stock counts stay correct?','A strong answer checks the label, quantity, and location, then scans each item as required. It reports any mismatch at once instead of guessing or adjusting records alone.'],
            ['mid','role','scheduling','Several orders are due at the same time and one truck is delayed. How do you prioritize?','A strong answer puts safety first, then deadlines and customer impact, and communicates with the supervisor and drivers. It updates the records so everyone sees the new plan.'],
            ['senior','behavioural','safety','Tell me about a time you stopped work or spoke up about a safety risk.','A strong answer names the hazard, the calm action taken, and how the supervisor was informed. It shows work restarting only after the risk was fixed.'],
            ['all','technical','inventory','What is the difference between picking, packing, and dispatch checks?','A strong answer explains picking the correct item and quantity, packing to protect and label the order, and dispatch checks of order, vehicle, and documents before loading.'],
            ['entry','role','safety','A box is too heavy or awkward to lift alone. What do you do?','A strong answer does not force the lift and asks for a team lift or approved equipment. It uses equipment only if trained and authorized, and keeps the path clear.'],
            ['mid','behavioural','communication','Tell me about a time a delivery or order mistake reached a customer.','A strong answer owns your part, explains how the team was informed, and shows how the order was corrected. It ends with the cause found and the change made.'],
            ['senior','technical','inventory systems','How would you investigate repeated stock count differences in one aisle?','A strong answer recounts carefully and checks receiving and picking records, labels, locations, and damage reports. It looks for a pattern and reports findings to the supervisor.'],
            ['all','role','safety','You see a spill or a blocked exit in the warehouse. What do you do first?','A strong answer warns people nearby, blocks the area if safe, and reports the hazard at once. It cleans only if trained and the material is safe, and keeps exits clear.'],
            ['entry','behavioural','reliability','Tell me about keeping accuracy during repetitive work.','A strong answer describes a steady pace, a simple checklist, and double checking labels. It mentions using breaks properly to stay alert.'],
            ['mid','technical','equipment safety','When should you use a forklift or pallet jack?','A strong answer says only when trained, certified where required, and authorized by the employer for that equipment. It includes pre use checks, reporting faults, and never carrying people or unsafe loads.'],
            ['senior','role','process improvement','Orders keep leaving late on Fridays. How would you find the cause and improve the flow?','A strong answer gathers times and volumes, finds the bottleneck, and checks staffing and cutoff times. It tests one change at a time and measures the result.'],
            ['all','behavioural','teamwork','Tell me about helping a new warehouse worker learn safely.','A strong answer shows each step, allows supervised practice, and checks understanding. It encourages questions and never lets a new worker use equipment without training.'],
            ['entry','technical','excel','How would you record damaged items in a simple spreadsheet or system?','A strong answer records the item code, quantity, location, date, and reason, with a photo if policy allows. It separates the damaged stock and informs the supervisor.'],
            ['mid','role','dispatch','A driver arrives but the paperwork does not match the load. What do you do?','A strong answer stops the dispatch, recounts the load, and checks labels against the documents. It involves the supervisor and corrects the records before anyone signs.'],
            ['senior','behavioural','leadership','Tell me about leading a shift through a sudden rush or breakdown.','A strong answer sets priorities with safety first, assigns clear roles, and keeps the team updated. It ends with a short review of what to improve next time.'],
            ['all','technical','scheduling','How do you plan your tasks at the start of a shift?','A strong answer reads the priorities and deadlines, checks equipment and materials, and plans breaks. It raises risks to the supervisor early rather than at the deadline.'],
            ['all','role','communication','Why should we hire you for this warehouse and logistics role?','A strong answer matches proven strengths to safety, accuracy, and reliability, with honest examples. It shows respect for training rules and a steady work ethic.'],
        ],
        'admin-office-assistant' => [
            ['all','behavioural','communication','Tell me about yourself and why office administration fits your background?','A strong answer links past experience to organization, clear communication, and reliable follow through. It ends with why this office and this role interest you.'],
            ['entry','technical','excel','How would you clean a spreadsheet with duplicate names and missing phone numbers?','A strong answer keeps a backup, sorts and filters to find duplicates, and checks the source records. It marks missing details for follow up and never invents contact information.'],
            ['mid','role','scheduling','Two managers need the same meeting room at the same time. How do you resolve it?','A strong answer checks attendees, urgency, and room needs, then offers fair alternatives. It confirms the final plan with both managers and updates the invites.'],
            ['senior','behavioural','confidentiality','Tell me about handling sensitive information at work.','A strong answer shows access only where needed, secure storage, and checking the recipient before sending. It includes reporting any mistake quickly so it can be fixed.'],
            ['all','technical','document management','How do you organize files so colleagues can find them later?','A strong answer uses clear file names, logical folders, dates, and version notes. It sets permissions carefully and archives old files instead of deleting them without approval.'],
            ['entry','role','communication','A visitor arrives without an appointment and the person they want is busy. What do you do?','A strong answer greets the visitor, follows sign in and security rules, and contacts the host. It offers a wait or a message and keeps the visitor informed.'],
            ['mid','behavioural','communication','Tell me about correcting an error in a letter, invoice, or record.','A strong answer explains how the error was found, who was informed, and how the source record was corrected. It checks related copies and adds a step to prevent a repeat.'],
            ['senior','technical','data analysis','How would you prepare a weekly office report from several lists?','A strong answer defines the fields needed, checks dates and duplicates, and verifies totals. It notes missing data honestly and presents a short clear summary.'],
            ['all','role','confidentiality','A caller asks for the personal phone number of a colleague. What do you say?','A strong answer declines politely and offers to take a message or share a work contact if policy allows. It verifies identity before handling any sensitive request.'],
            ['entry','behavioural','reliability','Tell me about managing many small tasks without missing deadlines.','A strong answer uses a priority list and calendar reminders, and updates requesters when plans change. It shows checking finished work before sending it out.'],
            ['mid','technical','scheduling','How would you schedule a meeting across offices with different availability?','A strong answer checks calendars and time zones, shares an agenda, and books the room or video link. It sends reminders and names who will take notes.'],
            ['senior','role','project management','The office is moving to a new filing system. How would you plan the change?','A strong answer inventories current files, agrees categories and permissions, and pilots with one team first. It includes training, a backup, and a clear timeline.'],
            ['all','behavioural','teamwork','Tell me about supporting a colleague during a busy period.','A strong answer asks what matters most, takes on clear tasks, and gives progress updates. It hands work back cleanly with notes on what remains.'],
            ['entry','technical','email','How do you keep a shared inbox organized?','A strong answer flags urgent mail, assigns an owner to each item, and uses approved templates where suitable. It archives completed threads and protects private information.'],
            ['mid','role','customer care','A client complains they received no reply for three days. What do you do?','A strong answer apologizes, checks the record, and either answers or escalates with a clear time. It logs the follow up so the client is not left waiting again.'],
            ['senior','behavioural','leadership','Tell me about improving an office process that saved time or reduced errors.','A strong answer describes the original problem, the change made, and how colleagues were trained. It reports the result honestly without invented numbers.'],
            ['all','technical','presentation','How do you make a document easy to read before sending it?','A strong answer uses clear headings and spacing, proofreads names, dates, and numbers, and checks attachments. It sends a PDF when the format must stay fixed.'],
            ['all','role','communication','Why should we hire you for this admin and office assistant role?','A strong answer matches proven strengths to organization, confidentiality, and calm communication. It shows a plan to learn office systems quickly and support the team.'],
        ],
        'virtual-assistant' => [
            ['all','behavioural','communication','Tell me about yourself and why virtual assistant work fits you?','A strong answer links past experience to organization, clear written communication, and reliable remote work. It ends with the kinds of clients and tasks you support best.'],
            ['entry','technical','scheduling','How do you schedule meetings for a client in another time zone?','A strong answer confirms the time zone, sets the calendar correctly, and writes both times in the invite. It watches for daylight saving changes and sends a reminder.'],
            ['mid','role','async communication','A client sends a vague task and will be offline for hours. How do you proceed?','A strong answer restates the goal, checks the available files, and completes the safe parts first. It lists clear questions in a shared place and notes the deadline.'],
            ['senior','behavioural','confidentiality','Tell me about protecting client passwords or private files.','A strong answer uses an approved password manager and two factor authentication, with access limited to what the task needs. It never shares credentials in chat and reports any risk at once.'],
            ['all','technical','document management','How do you organize client files and task notes remotely?','A strong answer uses clear names, folders, and permissions, and shares links where suitable. It keeps version notes so the client can see what changed.'],
            ['entry','role','communication','You may miss a deadline because of an internet or power problem. What do you do?','A strong answer informs the client early, explains the impact, and offers a backup plan with a new time. It saves work in an approved cloud location when allowed.'],
            ['mid','behavioural','reliability','Tell me about juggling tasks for more than one client or manager.','A strong answer keeps separate task lists and files, protects confidentiality between clients, and uses time blocks. It is honest about capacity before accepting more work.'],
            ['senior','technical','automation tools','How would you automate a repeated admin task without risking errors?','A strong answer maps the steps, tests on a small sample, and adds checks before wider use. It gets client approval, keeps a manual fallback, and monitors results.'],
            ['all','role','customer care','A customer of your client emails angrily about a delayed reply. How do you respond on behalf of the client?','A strong answer uses the approved tone, acknowledges the delay, and gives facts with a next step and time. It escalates sensitive cases and logs the exchange.'],
            ['entry','behavioural','communication','Tell me about asking clarifying questions without slowing work down.','A strong answer groups questions together, gives examples, and proposes an option for the client to approve. It states when an answer is needed to meet the deadline.'],
            ['mid','technical','excel','How would you update a client tracker and spot overdue tasks?','A strong answer keeps status, owner, and due date current, then sorts or filters by due date. It verifies entries against source messages and sends a short summary.'],
            ['senior','role','project management','A client wants you to coordinate a launch with designers and writers. How do you run it?','A strong answer builds a plan with owners and deadlines across time zones, plus regular check ins. It tracks risks and approvals so nothing waits without an owner.'],
            ['all','behavioural','confidentiality','Tell me about a mistake you made remotely and how you told the client.','A strong answer shows prompt disclosure, the impact explained plainly, and the fix completed. It adds a prevention step and protects any private data involved.'],
            ['entry','technical','email','How do you manage a client inbox each day?','A strong answer sorts urgent items first, drafts replies for approval where needed, and uses labels or folders. It keeps a follow up list and deletes nothing important without an agreed rule.'],
            ['mid','role','research','A client asks for research on competitors. How do you present the findings?','A strong answer compares the same fields for each competitor, cites sources with dates, and separates facts from opinion. It ends with a short summary and clear choices.'],
            ['senior','behavioural','leadership','Tell me about improving a client system or workflow.','A strong answer names the pain point, tests a small change first, and writes simple training notes. It reports the result honestly without invented numbers.'],
            ['all','technical','async communication','What makes a good end of day update for a remote client?','A strong answer lists what is done, what is pending, blockers, and decisions needed, with links to the work. It gives next steps with times and the time zone stated.'],
            ['all','role','communication','Why should we hire you as a virtual assistant?','A strong answer matches proven strengths to the client tasks, time zone needs, and tools, with honest examples. It shows confidentiality, clear async updates, and reliable follow through.'],
        ],
        'finance-accounting' => [
            ['all','behavioural','communication','Tell me about yourself and why you are interested in finance and accounting work.','A strong answer gives a brief background, names relevant skills such as accuracy and record keeping, and connects them to the role. It stays honest about experience and ends with what the candidate wants to contribute.'],
            ['entry','behavioural','teamwork','Tell me about a time you worked with others to meet a deadline.','A strong answer explains the task, the candidate role in the team, and how they communicated progress. It shows reliability and what they learned about planning ahead.'],
            ['mid','behavioural','communication','Describe a time you had to explain a finance issue to someone without a finance background.','A strong answer uses plain language, checks understanding, and avoids jargon. It shows patience and confirms the agreed next steps in writing where needed.'],
            ['senior','behavioural','leadership','Tell me about a time you improved a finance process or helped a team work more accurately.','A strong answer identifies the problem, the change made, and how the team was involved. It mentions controls, training, and how results were checked without inventing numbers.'],
            ['all','behavioural','accuracy','Tell me about a mistake you made at work or in your studies and how you handled it.','A strong answer owns the mistake early, explains the correction, and describes a check added to prevent a repeat. It shows honesty rather than blame.'],
            ['entry','technical','accounting','What is the difference between a debit and a credit, and can you give a simple example?','A strong answer explains that debits and credits are the two sides of a transaction and that total debits must equal total credits. It gives a clear example such as recording a cash sale or an expense paid from the bank.'],
            ['mid','technical','accounting','How do you approach a month end close and a bank reconciliation?','A strong answer lists cut off checks, matching bank items to the ledger, investigating old or unusual items, and documenting adjustments. It stresses review, deadlines, and escalating unexplained differences.'],
            ['senior','technical','financial modeling','How do you build a forecast and test whether its assumptions are reasonable?','A strong answer starts from source data, states key assumptions, links drivers clearly, and runs sensitivity checks on major variables. It also compares forecast results with actuals and explains variances.'],
            ['all','technical','excel','How do you use Excel to check a large list of transactions for errors?','A strong answer mentions sorting, filters, pivot tables, lookup checks, duplicate checks, and control totals. It also covers protecting formulas and keeping a clear audit trail of changes.'],
            ['entry','technical','accounts payable','What checks would you make before paying a supplier invoice?','A strong answer covers matching the invoice to the purchase order and delivery evidence, checking amounts and tax, and confirming bank details through an approved process. It notes approval limits and duplicate payment checks.'],
            ['mid','technical','variance analysis','A department is well over budget this month. How would you investigate?','A strong answer checks timing, coding errors, one off items, price and volume changes, and compares with prior periods. It presents findings clearly and separates facts from possible causes.'],
            ['senior','role','cash flow','Cash flow is tight next month and your manager asks for options. What would you do?','A strong answer prepares a short term cash forecast, lists payment priorities and due dates, and flags risks early. It suggests realistic options such as timing payments within agreed terms and speeding up collections, without promising outcomes.'],
            ['all','role','accuracy','An expense claim is missing receipts and the employee wants it paid today. How do you respond?','A strong answer stays polite, explains the policy and evidence needed, and offers help to complete the claim. It does not bypass approval rules or invent supporting documents.'],
            ['entry','role','accuracy','You notice you entered an amount incorrectly after submitting your work. What do you do?','A strong answer informs the supervisor promptly, corrects the entry through the proper process, and checks whether reports were affected. It adds a personal check such as reviewing totals before submission.'],
            ['mid','role','communication','Your manager asks for final numbers before reconciliations are complete. How do you handle it?','A strong answer explains what is ready, what is still outstanding, and the risk of using unverified figures. It offers a clearly labelled draft with a time for final numbers.'],
            ['senior','role','internal controls','An audit finds that one person can create a supplier and approve payments. What would you recommend?','A strong answer recommends separating duties, independent approval, and regular review of supplier master changes. It also covers training, access reviews, and monitoring for exceptions.'],
            ['all','role','confidentiality','A colleague asks you for details of another employee pay. What do you do?','A strong answer refuses to share confidential payroll information and directs the colleague to the proper channel for their own pay questions. It treats confidentiality as a core duty.'],
            ['all','behavioural','communication','Why should we hire you for this finance or accounting role?','A strong answer summarises relevant skills, accuracy, confidentiality, and willingness to learn the organisation systems. It links these strengths to the needs in the job description without claiming certifications or experience the candidate does not have.'],
        ],
        'human-resources' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in human resources.','A strong answer gives a brief background, shows interest in people and fair processes, and names relevant skills such as listening and organisation. It connects these strengths to the role honestly.'],
            ['entry','behavioural','confidentiality','Tell me about a time someone trusted you with sensitive information. How did you handle it?','A strong answer shows the information was kept private and shared only where there was a clear need and permission or duty. It avoids repeating the sensitive detail in the interview.'],
            ['mid','behavioural','conflict resolution','Describe a time you helped resolve a disagreement between colleagues.','A strong answer listens to both sides, focuses on facts and impact, and agrees clear next steps. It shows neutrality, follow up, and escalation where the issue was beyond their role.'],
            ['senior','behavioural','leadership','Tell me about a time you led a change that affected employees.','A strong answer explains the reason for change, consultation, clear communication, and support for managers. It mentions feedback loops and honest reporting of what worked and what did not.'],
            ['all','behavioural','communication','Tell me about a difficult conversation you had to handle.','A strong answer prepares facts, chooses a private setting, listens, and stays respectful and clear. It ends with agreed actions and a record where appropriate.'],
            ['entry','technical','onboarding','What makes a good onboarding process for a new employee?','A strong answer covers documents, equipment, system access, a first week plan, introductions, and check ins. It stresses accuracy of personal data and a named contact for questions.'],
            ['mid','technical','hr analytics','How would you use data to understand staff turnover or absence?','A strong answer defines the measures, checks data quality, looks at trends by team and tenure, and combines numbers with exit feedback. It avoids drawing firm conclusions from small samples.'],
            ['senior','technical','workforce planning','How do you approach workforce planning and succession for key roles?','A strong answer links business plans to skills needs, identifies critical roles and risks, and builds development and recruitment options. It reviews the plan regularly with leaders.'],
            ['all','technical','presentation','How would you present HR results to a manager who is short on time?','A strong answer leads with the main message, uses a few clear visuals, and explains what action is needed. It keeps personal data out of the presentation and offers detail separately.'],
            ['entry','technical','recruitment','How do you screen applications fairly against a job description?','A strong answer uses the essential criteria, applies them consistently, and records reasons. It avoids assumptions based on personal characteristics and flags unclear cases for review.'],
            ['mid','technical','policy','An employee asks about a policy you are unsure of. What do you do?','A strong answer checks the current policy and local requirements, and seeks advice from a senior colleague or legal support where needed. It does not guess or give legal advice beyond the role.'],
            ['senior','role','employee relations','A restructure will affect several roles. How would you support the process?','A strong answer plans consultation, clear timelines, manager briefing, and individual support. It stresses fairness, accurate records, confidentiality, and following local employment requirements.'],
            ['all','role','employee relations','An employee tells you they are being harassed and asks you to keep it secret. What do you do?','A strong answer listens with care, explains the limits of confidentiality, and follows the reporting process promptly. It does not promise secrecy, investigate beyond the role, or share details widely.'],
            ['entry','role','recruitment','A candidate arrives for an interview but the panel is delayed. How do you handle it?','A strong answer welcomes the candidate, apologises, gives a realistic update, and offers water and a quiet place to wait. It keeps the candidate informed and protects a fair interview experience.'],
            ['mid','role','recruitment','A manager wants to hire a friend without following the recruitment process. What do you say?','A strong answer explains the fairness and risk reasons for the process and offers to include the friend in a proper shortlist if they meet the criteria. It stays firm, respectful, and documents the decision.'],
            ['senior','role','hr analytics','Morale and retention are falling in one department. How would you respond?','A strong answer reviews data, listens to employees and managers, and checks workload, leadership, pay, and development factors. It agrees measurable actions and reviews progress openly.'],
            ['all','role','confidentiality','A manager asks for details of an employee medical condition behind an accommodation request. What do you share?','A strong answer shares only the work adjustments the manager needs to implement, not private medical details. It follows consent and policy and keeps records secure.'],
            ['all','behavioural','communication','Why should we hire you for this human resources role?','A strong answer summarises people skills, fairness, confidentiality, organisation, and relevant systems experience. It links these to the job needs without inventing experience or qualifications.'],
        ],
        'banking-financial-services' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in banking and customer service.','A strong answer gives a brief background, highlights service, accuracy, and trust, and connects them to the role. It is honest about experience and shows interest in helping customers safely.'],
            ['entry','behavioural','banking service','Tell me about a time you stayed patient with a difficult customer or person.','A strong answer listens first, stays calm, and focuses on solving the problem step by step. It shows respect and knows when to ask a supervisor for help.'],
            ['mid','behavioural','teamwork','Describe a busy day when your team had to work together to serve customers well.','A strong answer explains priorities, clear communication, and helping colleagues without neglecting accuracy. It shows awareness of queues, security, and customer needs.'],
            ['senior','behavioural','leadership','Tell me about a time you coached a colleague to improve service or reduce errors.','A strong answer gives specific, kind feedback, practises the task together, and follows up. It focuses on learning and controls rather than blame.'],
            ['all','behavioural','integrity','Tell me about a time you noticed an error or something that did not look right. What did you do?','A strong answer reports the issue promptly through the proper channel and does not cover it up. It shows honesty even when raising the issue was uncomfortable.'],
            ['entry','technical','cash handling','How do you count cash and balance your drawer or till accurately?','A strong answer counts carefully, separates denominations, records transactions as they happen, and recounts when totals differ. It follows dual control and reports differences immediately.'],
            ['mid','technical','fraud awareness','What warning signs might suggest a customer is being scammed into making a transfer?','A strong answer mentions urgency, secrecy, coaching by a third party, unusual payees, and stories that keep changing. It pauses the transaction, asks careful questions, and escalates under policy.'],
            ['senior','technical','cash handling','What controls help prevent cash losses and internal fraud in a branch or service centre?','A strong answer covers dual control, surprise counts, access limits, audit trails, and rotation of duties. It also stresses training and prompt reporting of exceptions.'],
            ['all','technical','confidentiality','How do you protect customer information during everyday service?','A strong answer verifies identity before sharing details, keeps screens and documents secure, and shares information only on a need to know basis. It never discusses customer matters in public areas.'],
            ['entry','technical','banking service','What checks are needed before opening an account for a new customer?','A strong answer covers identity documents, address evidence where required, and understanding the purpose of the account. It follows the checklist and escalates anything unclear rather than guessing.'],
            ['mid','technical','banking service','A customer disputes a transaction on their account. How do you handle it?','A strong answer listens, secures the account if needed, records the facts and dates, and starts the dispute process with clear timelines. It does not promise a refund outcome before investigation.'],
            ['senior','role','fraud awareness','You suspect an older customer is being pressured by someone to withdraw a large sum. What do you do?','A strong answer speaks with the customer privately, asks open questions, and follows safeguarding and fraud escalation procedures. It delays action where policy allows and involves a manager promptly.'],
            ['all','role','banking service','A customer is angry about a fee on their account. How do you respond?','A strong answer listens, explains the fee in plain language, and checks whether it was applied correctly. It offers options within policy and escalates if the customer remains unhappy.'],
            ['entry','role','banking service','The system goes down and a long queue is forming. What do you do?','A strong answer informs customers honestly, gives time updates, and prioritises urgent needs under manager guidance. It keeps cash and documents secure and does not use unsafe workarounds.'],
            ['mid','role','banking service','A customer asks you which investment will give the best return. How do you respond?','A strong answer explains that returns cannot be promised and that personal advice must come from a properly authorised colleague. It offers a referral and general information only, within the limits of the role.'],
            ['senior','role','integrity','Your team is behind target and a colleague suggests selling a product a customer does not need. What do you do?','A strong answer refuses the unsuitable sale, reminds the team that customer needs and suitability come first, and raises the concern with management. It protects trust over short term targets.'],
            ['all','role','fraud awareness','A customer reports a lost card and a transaction they do not recognise. What are your first steps?','A strong answer blocks the card, verifies identity, reviews recent activity with the customer, and starts the fraud report process. It gives clear next steps and safety advice.'],
            ['all','behavioural','communication','Why should we hire you for this banking role?','A strong answer summarises service skills, accuracy, confidentiality, and fraud awareness. It links these to customer trust and the job description without claiming licences or experience the candidate does not have.'],
        ],
        'healthcare-support' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in healthcare support.','A strong answer gives a brief background, shows compassion and reliability, and understands the support role. It connects personal strengths to safe, respectful patient care.'],
            ['entry','behavioural','patient care','Tell me about a time you helped someone who was anxious or unwell.','A strong answer listens, stays calm, respects dignity and privacy, and gets help from qualified staff when needed. It does not describe giving medical advice beyond the role.'],
            ['mid','behavioural','teamwork','Describe how you would hand over important information to a nurse or the next shift.','A strong answer gives clear, factual updates on care given, changes noticed, and tasks outstanding. It checks understanding and records information accurately.'],
            ['senior','behavioural','leadership','Tell me about a time you helped a new support worker learn safe practice.','A strong answer demonstrates the task, observes practice, gives kind feedback, and reinforces scope of practice. It encourages questions and escalation rather than guessing.'],
            ['all','behavioural','communication','Tell me about a stressful situation and how you stayed calm and safe.','A strong answer prioritises safety, communicates clearly, and asks for help early. It reflects on what helped and what they would do next time.'],
            ['entry','technical','infection control','What are the key steps for hand hygiene and using personal protective equipment?','A strong answer covers cleaning hands before and after care, after glove removal, and when moving between tasks. It mentions choosing, putting on, removing, and disposing of protective equipment safely.'],
            ['mid','technical','patient care','How do you support a patient to move or transfer safely?','A strong answer checks the care plan, explains each step, uses correct equipment and help, and stops if the patient is in pain or dizzy. It reports changes to the nurse promptly.'],
            ['senior','technical','patient care','What changes in a patient would you report to the nurse straight away?','A strong answer mentions breathing difficulty, chest pain, sudden confusion, falls, bleeding, or a sharp change in condition. It states facts observed, the time noticed, and actions taken within scope.'],
            ['all','technical','privacy','How do you protect patient privacy and keep records accurate?','A strong answer shares information only with the care team, keeps conversations private, and records facts promptly and clearly. It never discusses patients outside work or on social media.'],
            ['entry','technical','patient care','How do you help a patient with meals and fluids safely?','A strong answer checks the care plan for diet, allergies, and swallowing needs, positions the patient upright where required, and records intake. It escalates coughing, refusal, or concerns to the nurse.'],
            ['mid','technical','patient care','How do you communicate with a patient living with dementia who is distressed?','A strong answer uses a calm voice, simple choices, familiar routines, and checks for pain, hunger, or toilet needs. It involves the nurse and family knowledge where appropriate and avoids arguing.'],
            ['senior','role','patient safety','A patient has fallen but says they feel fine. What do you do?','A strong answer stays with the patient, calls the nurse immediately, and does not move them until assessed. It completes an incident report with factual details and follows the care plan afterwards.'],
            ['all','role','patient care','A patient asks you what their diagnosis means or whether they should take a medicine. How do you respond?','A strong answer listens with empathy, explains that the nurse or doctor can answer, and passes the question on promptly. It does not diagnose, interpret results, or advise on medication.'],
            ['entry','role','patient care','A patient refuses personal care. What do you do?','A strong answer respects the refusal, asks about concerns, offers choices or a later time, and informs the nurse. It protects dignity and never forces care except where immediate safety duties and senior direction apply.'],
            ['mid','role','privacy','A family member asks for details about a patient condition. How do you respond?','A strong answer is kind, checks what the patient has consented to share, and directs clinical questions to the nurse. It does not disclose private information without proper authority.'],
            ['senior','role','teamwork','Your shift is short staffed and several patients need help at once. How do you prioritise?','A strong answer assesses immediate safety risks, informs the nurse in charge, and agrees priorities as a team. It communicates delays honestly to patients and does not cut corners on infection control or safe moving.'],
            ['all','role','infection control','You find a spill of body fluid on the floor. What are your first steps?','A strong answer keeps people away, puts on protective equipment, follows the spill cleaning procedure, and disposes of waste safely. It cleans hands afterwards and reports any exposure or shortage of supplies.'],
            ['all','behavioural','communication','Why should we hire you for this healthcare support role?','A strong answer summarises compassion, reliability, teamwork, privacy, and infection control. It shows clear understanding of scope of practice and escalating to nurses and doctors.'],
        ],
        'teaching-education' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in teaching or education support.','A strong answer gives a brief background, shows commitment to learners, and names relevant strengths such as patience and planning. It connects these to the age group and role honestly.'],
            ['entry','behavioural','communication','How do you build rapport with learners who are shy or new to the class?','A strong answer learns names, uses welcoming routines, offers low pressure ways to join in, and notices small progress. It keeps boundaries professional and inclusive.'],
            ['mid','behavioural','communication','Tell me about a difficult conversation with a parent or caregiver and how you handled it.','A strong answer listens first, shares evidence calmly, and agrees next steps for the learner. It keeps the focus on support and involves senior staff where needed.'],
            ['senior','behavioural','leadership','Tell me about a time you helped colleagues improve teaching or learner outcomes.','A strong answer shares practice, observes or plans together, and reviews learner work as evidence. It supports colleagues respectfully and follows up on agreed actions.'],
            ['all','behavioural','reflection','Tell me about a lesson or activity that did not go well. What did you learn?','A strong answer is honest about what happened, checks learner understanding as evidence, and explains changes made next time. It shows reflection rather than blaming learners.'],
            ['entry','technical','lesson planning','How do you plan a lesson with a clear objective?','A strong answer states what learners will know or do, sequences activities, plans checks for understanding, and prepares resources and support. It includes a way to close and assess the objective.'],
            ['mid','technical','assessment','How do you use formative assessment and feedback during learning?','A strong answer uses questions, short tasks, and observation to spot gaps, then adjusts teaching. Feedback is specific, kind, and tells the learner the next step.'],
            ['senior','technical','lesson planning','How do you plan a unit so that all learners can make progress?','A strong answer maps prior knowledge, key concepts, vocabulary, and assessment points across lessons. It plans support and challenge, checks data honestly, and adapts where learners are stuck.'],
            ['all','technical','classroom management','What routines help you keep a class calm and focused?','A strong answer covers clear expectations, consistent entry and exit routines, positive recognition, and calm corrections. It explains how routines are taught and practised, not just enforced.'],
            ['entry','technical','inclusion','How do you support learners with different needs in the same class?','A strong answer follows individual plans, breaks tasks into steps, offers varied ways to respond, and works with support staff. It keeps expectations high and checks understanding often.'],
            ['mid','technical','safeguarding','What signs might raise a safeguarding concern, and what should you do?','A strong answer mentions changes in behaviour, unexplained injuries, neglect signs, or a disclosure. It records facts, reports promptly to the safeguarding lead, and does not investigate alone.'],
            ['senior','role','classroom management','Disruption in a class is persistent and affecting learning. How would you respond?','A strong answer reviews routines, seating, lesson pace, and individual needs, and agrees consistent responses with colleagues. It involves pastoral or senior staff and parents where appropriate, with safety first.'],
            ['all','role','safeguarding','A student tells you something worrying about home and asks you not to tell anyone. What do you do?','A strong answer listens calmly, thanks the student, and explains that the information must be shared to keep them safe. It records the student words and reports to the safeguarding lead the same day.'],
            ['entry','role','lesson planning','The technology fails at the start of your lesson. What do you do?','A strong answer stays calm, switches to a prepared backup activity that meets the objective, and keeps learners engaged. It reports the fault after the lesson.'],
            ['mid','role','assessment','A parent challenges a grade you gave. How do you respond?','A strong answer explains the criteria, shows evidence from the work, and listens to the concern. It corrects genuine errors, keeps assessment honest, and agrees support for improvement.'],
            ['senior','role','assessment','Results show one group of learners is falling behind. What would you do?','A strong answer checks the data carefully, looks at attendance, prior attainment, and teaching approaches, and plans targeted support. It sets review points and reports progress honestly.'],
            ['all','role','safeguarding','You hear that students are sharing hurtful messages about a classmate online. What do you do?','A strong answer supports the targeted student, preserves evidence through school process, and reports to pastoral or safeguarding staff. It does not ignore it or promise outcomes before the school investigates.'],
            ['all','behavioural','communication','Why should we hire you for this teaching or education role?','A strong answer summarises subject or support skills, classroom routines, inclusion, safeguarding awareness, and honest assessment. It links these strengths to learner progress without inventing results.'],
        ],
        'hospitality-food-service' => [
            ['all','behavioural','communication','Tell me about yourself and why you want to work in hospitality or food service.','A strong answer gives a brief background, shows enjoyment of serving people, and names strengths such as teamwork and reliability. It connects these to the role and shift pattern honestly.'],
            ['entry','behavioural','teamwork','Tell me about a time you helped your team during a busy period.','A strong answer explains the rush, the tasks taken on, and clear communication with colleagues. It shows calm prioritising without cutting food safety corners.'],
            ['mid','behavioural','customer service','Describe a time you dealt with an unhappy guest or customer.','A strong answer listens, apologises for the experience, and agrees a fair solution within policy. It follows up and informs a manager where needed.'],
            ['senior','behavioural','leadership','Tell me about a time you led a shift or trained a new team member.','A strong answer briefs the team, sets priorities, demonstrates standards, and checks work supportively. It covers food safety, service timing, and closing checks.'],
            ['all','behavioural','customer service','Tell me about a mistake you made with an order and how you fixed it.','A strong answer owns the mistake, apologises, corrects the order quickly, and checks the guest is satisfied. It adds a check to prevent the same error.'],
            ['entry','technical','food safety','What are the basics of food safety when handling and storing food?','A strong answer covers handwashing, separating raw and ready to eat foods, correct storage temperatures, labelling and dates, and cleaning as you go. It mentions reporting illness to a manager.'],
            ['mid','technical','food safety','How do you handle an order for a guest with a food allergy?','A strong answer confirms the allergy, informs the kitchen and manager, uses clean equipment and surfaces, and labels the dish clearly. It never guesses ingredients and checks labels or recipes.'],
            ['senior','technical','inventory','How do you control stock, waste, and ordering in a kitchen or service area?','A strong answer uses stock counts, date rotation, portion standards, and waste records to guide orders. It balances availability with freshness and cost without risking food safety.'],
            ['all','technical','communication','How do you make sure orders are accurate from guest to kitchen to table?','A strong answer repeats the order back, notes special requests clearly, checks the dish before serving, and confirms with the guest. It communicates delays early.'],
            ['entry','technical','food safety','How do you clean and sanitise surfaces and equipment safely?','A strong answer follows the cleaning schedule, uses chemicals as labelled with protective equipment where required, and allows contact time. It keeps chemicals away from food and records completed checks.'],
            ['mid','technical','customer service','How do you give good service during a busy service without rushing guests?','A strong answer greets promptly, manages expectations on waiting times, checks back at the right moments, and keeps tables maintained. It suggests extras honestly only where they suit the guest.'],
            ['senior','role','food safety','A guest says they became ill after eating with you yesterday. What do you do?','A strong answer listens with care, records details factually, informs the manager immediately, and follows reporting procedures. It does not diagnose the cause or admit liability before investigation.'],
            ['all','role','food safety','A guest asks whether a dish contains nuts and you are not sure. What do you do?','A strong answer does not guess, checks with the kitchen or manager and ingredient labels, and offers a safe alternative. It treats allergy questions as safety issues, not service delays.'],
            ['entry','role','customer service','You serve the wrong dish to a table. How do you recover the situation?','A strong answer apologises, removes the dish, confirms the correct order, and prioritises the replacement with the kitchen. It checks back and informs a manager if the guest remains unhappy.'],
            ['mid','role','customer service','Guests are waiting much longer than promised for a table or food. How do you handle it?','A strong answer updates guests honestly, gives realistic times, and offers options such as waiting elsewhere or rebooking. It keeps the team informed and stays courteous under pressure.'],
            ['senior','role','teamwork','Two team members call in sick before a peak shift. How do you reorganise?','A strong answer informs management, prioritises safety and core service, reassigns stations by skill, and may simplify the menu or bookings with approval. It supports the remaining team and reviews afterwards.'],
            ['all','role','customer service','A guest appears intoxicated and is becoming disruptive. What do you do?','A strong answer stays calm, involves the manager or security, and follows policy and local law on further service. It protects other guests and staff and does not argue or physically intervene beyond training.'],
            ['all','behavioural','communication','Why should we hire you for this hospitality or food service role?','A strong answer summarises service skills, teamwork, reliability, and food safety awareness. It links these to guest experience and the job needs without inventing experience.'],
        ],
        'social-media-manager' => [
            ['all','behavioural','communication','Tell me about yourself and your experience with social media.','A strong answer gives a short background, names platforms you have actually used, and links your skills to this role without inventing results.'],
            ['entry','behavioural','communication','Tell me about a time you had to learn a new platform or tool quickly.','A strong answer explains what you learned, how you practised, and what you produced while being honest about your starting level.'],
            ['mid','behavioural','content planning','Tell me about a campaign or post series that did not perform as hoped.','A strong answer describes the goal, the honest metrics, what you learned, and the change you made next instead of blaming the audience.'],
            ['senior','behavioural','communication','Tell me about a time you disagreed with a client or manager about content direction.','A strong answer shows listening, evidence from audience data, a clear recommendation, and respect for the final decision.'],
            ['all','behavioural','communication','How do you handle negative comments or criticism in public?','A strong answer stays calm, acknowledges the concern, avoids arguing, moves private details to a private channel, and follows policy.'],
            ['entry','behavioural','content planning','Describe how you stay organized when several posts are due on the same day.','A strong answer mentions a calendar, priorities, deadlines, checking details, and asking early if a deadline is at risk.'],
            ['all','technical','content planning','How do you plan a week of content for a small business?','A strong answer covers audience needs, content pillars, formats, posting times, approvals, and space for timely updates.'],
            ['mid','technical','data analysis','Which metrics do you watch, and how do you report them honestly?','A strong answer names reach, engagement, clicks, and conversions where relevant, explains context, and never hides weak results or buys followers.'],
            ['senior','technical','data analysis','How would you test whether a new content format is worth continuing?','A strong answer sets a clear goal, a fair test period, a comparison baseline, and a decision rule based on real audience response.'],
            ['entry','technical','copywriting','How do you write a caption that is clear and fits the brand voice?','A strong answer starts with the main message, uses plain language, keeps the tone consistent, and checks spelling before posting.'],
            ['all','technical','accessibility','How do you make social posts more accessible?','A strong answer mentions alt text, captions for video, clear contrast, readable text size, and avoiding meaning carried by colour alone.'],
            ['mid','technical','copyright','What do you check before using a photo, song, or font in a post?','A strong answer checks ownership, licence terms, credit requirements, and expiry dates, and uses approved sources when unsure.'],
            ['senior','role','content planning','A manager asks you to buy followers to look bigger before a launch. What do you do?','A strong answer declines politely, explains the trust and reach risks, and offers honest growth tactics tied to real customers.'],
            ['all','role','communication','A customer complains publicly about a late delivery. How do you reply?','A strong answer apologizes, shows empathy, avoids sharing private details, gives a next step, and follows up until resolved.'],
            ['entry','role','content planning','You notice a scheduled post has the wrong price. What do you do?','A strong answer pauses the post if possible, checks the correct price with the owner, corrects every channel, and notes the error.'],
            ['mid','role','brand voice','How would you adapt one message for LinkedIn, Instagram, and TikTok?','A strong answer keeps the core message, changes format and tone for each audience, and respects platform norms and length.'],
            ['senior','role','data analysis','Sales are flat but likes are rising. How do you explain this to leadership?','A strong answer separates vanity metrics from business results, checks the path to purchase, and proposes a focused test.'],
            ['all','role','communication','Why should we hire you for this social media role?','A strong answer connects your real experience, planning habits, honest reporting, and care for the audience to the needs of this employer.'],
        ],
        'graphic-designer' => [
            ['all','behavioural','communication','Tell me about yourself and the kind of design work you do best.','A strong answer gives a brief background, names real tools and project types, and shows fit for this role without overstating experience.'],
            ['entry','behavioural','graphic design','Tell me about a design project you are proud of and why.','A strong answer explains the brief, your choices, the feedback you used, and what the final work achieved.'],
            ['mid','behavioural','communication','Tell me about a time a client asked for many revisions.','A strong answer shows patience, clear questions about goals, organized versions, and agreement on scope and deadlines.'],
            ['senior','behavioural','presentation','Tell me about a time you presented design options to a difficult stakeholder.','A strong answer explains options in plain language, links choices to audience and business goals, and listens before defending.'],
            ['all','behavioural','communication','How do you receive critical feedback on your work?','A strong answer listens fully, separates taste from brief problems, asks clarifying questions, and revises with a clear plan.'],
            ['entry','behavioural','graphic design','Describe how you manage your time when two design tasks are urgent.','A strong answer checks priority and deadline, communicates early, breaks work into steps, and protects quality checks.'],
            ['all','technical','graphic design','How do you use layout, spacing, and hierarchy to guide the eye?','A strong answer explains clear headings, alignment, white space, contrast, and one main focal point per design.'],
            ['mid','technical','photoshop','How do you prepare an image in Photoshop for print and for web?','A strong answer covers resolution, colour mode, file format, compression, and checking the export at final size.'],
            ['senior','technical','graphic design','How do you build a simple brand system that others can use correctly?','A strong answer covers logo use, colours, fonts, spacing rules, templates, examples, and clear do and do not guidance.'],
            ['entry','technical','graphic design','What do you check before sending a final design file?','A strong answer checks spelling, alignment, image quality, bleed or margins where needed, file naming, and the correct format.'],
            ['all','technical','accessibility','How do you make a flyer or social graphic accessible?','A strong answer uses readable type, strong contrast, clear hierarchy, alt text where digital, and avoids tiny low contrast text.'],
            ['mid','technical','copyright','What do you check before using a stock image or a downloaded font?','A strong answer checks the licence, permitted uses, credit needs, and whether commercial use is allowed before delivery.'],
            ['senior','role','graphic design','A client wants you to copy a competitor design almost exactly. What do you do?','A strong answer explains copyright and brand risks, studies the goal behind the request, and offers an original direction.'],
            ['all','role','communication','A manager says make the logo bigger but the layout becomes crowded. How do you respond?','A strong answer asks about the goal, shows a balanced option, explains readability, and respects the final decision.'],
            ['entry','role','graphic design','You receive a brief with missing text and no images. What are your first steps?','A strong answer lists what is missing, asks focused questions, proposes a layout with placeholders, and confirms the deadline.'],
            ['mid','role','presentation','How would you explain your design choices to a non designer?','A strong answer uses plain words, connects choices to the audience and goal, and avoids jargon or vague claims.'],
            ['senior','role','graphic design','How do you keep quality high when a team produces many designs each week?','A strong answer uses templates, checklists, review steps, file standards, and coaching that helps others improve.'],
            ['all','role','communication','Why should we hire you for this graphic designer role?','A strong answer links your real portfolio, process, reliability, and care for brand and accessibility to this employer needs.'],
        ],
        'content-writer' => [
            ['all','behavioural','communication','Tell me about yourself and your experience as a content writer.','A strong answer gives a short background, names content types you have truly written, and connects your strengths to this role.'],
            ['entry','behavioural','copywriting','Tell me about a piece of writing you improved after feedback.','A strong answer explains the feedback, the changes you made, and what you learned about clarity or audience.'],
            ['mid','behavioural','content planning','Tell me about a time you wrote on a topic you knew little about.','A strong answer shows research from reliable sources, questions for subject experts, and honesty about limits.'],
            ['senior','behavioural','communication','Tell me about a time you pushed back on a brief that was unclear or risky.','A strong answer asks respectful questions, names the risk, proposes a better angle, and agrees on a clear brief.'],
            ['all','behavioural','communication','How do you handle tight deadlines without lowering quality?','A strong answer prioritizes, outlines first, confirms scope, communicates early, and still proofreads before sending.'],
            ['entry','behavioural','copywriting','Describe how you organize research notes for an article.','A strong answer groups sources, records links, marks quotes accurately, and separates facts from your own wording.'],
            ['all','technical','copywriting','How do you structure an article so readers stay engaged?','A strong answer uses a clear opening, helpful headings, short paragraphs, examples, and a useful closing next step.'],
            ['mid','technical','copywriting','How do you adapt your tone for different brands and audiences?','A strong answer studies brand voice guidance, audience needs, reading level, and examples, then checks consistency throughout.'],
            ['senior','technical','content planning','How do you plan content that supports a business goal, not just traffic?','A strong answer maps audience problems to stages of decision, sets honest measures, and reviews what leads to enquiries or sales.'],
            ['entry','technical','copywriting','What do you check during proofreading before you submit work?','A strong answer checks spelling, grammar, facts, names, links, headings, and whether the piece answers the brief.'],
            ['all','technical','accessibility','How do you write content that is accessible and easy to read?','A strong answer uses plain language, descriptive headings and links, short sentences, and alt text guidance for images.'],
            ['mid','technical','copyright','How do you avoid plagiarism and handle quotes or images correctly?','A strong answer writes in original words, credits sources, checks image and font licences, and never copies without permission.'],
            ['senior','role','copywriting','A client asks you to invent customer reviews or results. What do you do?','A strong answer declines, explains trust and legal risks, and offers to gather real testimonials or describe benefits honestly.'],
            ['all','role','communication','An editor returns heavy edits on your draft. How do you respond?','A strong answer reviews changes calmly, learns the style, asks about unclear edits, and improves the next draft.'],
            ['entry','role','content planning','You are given only a title and a deadline. What do you ask before writing?','A strong answer asks about audience, goal, length, tone, key points, sources, and where the content will appear.'],
            ['mid','role','data analysis','A blog post gets traffic but no enquiries. How would you improve it?','A strong answer checks search intent, opening clarity, trust proof, internal links, and the call to action without inventing numbers.'],
            ['senior','role','content planning','How would you build a simple editorial calendar for a small team?','A strong answer balances audience needs, seasons, formats, owners, deadlines, review steps, and reuse of strong content.'],
            ['all','role','communication','Why should we hire you for this content writer role?','A strong answer connects your real writing samples, research care, clear style, and reliability to the needs of this employer.'],
        ],
        'data-entry' => [
            ['all','behavioural','communication','Tell me about yourself and your experience with data entry or office work.','A strong answer gives a brief background, names systems you have used, and highlights accuracy and reliability without inventing speed claims.'],
            ['entry','behavioural','typing accuracy','Tell me about a time you caught an error before it caused a problem.','A strong answer explains how you spotted it, how you corrected it, and what check you added afterward.'],
            ['mid','behavioural','communication','Tell me about a time you had a large backlog with a tight deadline.','A strong answer shows prioritization, steady pace, progress updates, and quality checks instead of rushing blindly.'],
            ['senior','behavioural','data analysis','Tell me about a time you improved a data process for a team.','A strong answer describes the problem, the simple change, how others were trained, and the honest effect on errors or time.'],
            ['all','behavioural','communication','How do you stay focused during repetitive work?','A strong answer mentions short checks, clear batches, breaks as allowed, and reviewing work in a fresh pass.'],
            ['entry','behavioural','typing accuracy','Describe how you respond when you realize you made a typing mistake.','A strong answer owns the error quickly, corrects the record, checks nearby entries, and tells the supervisor if needed.'],
            ['all','technical','excel','What basic Excel or spreadsheet skills do you use for data entry?','A strong answer names sorting, filters, simple formulas, formatting, and careful checks, limited to skills you truly have.'],
            ['mid','technical','typing accuracy','How do you balance speed with accuracy when entering many records?','A strong answer uses steady rhythm, batch checks, validation rules, and spot checks rather than speed alone.'],
            ['senior','technical','data analysis','How do you clean a messy list with duplicates and missing fields?','A strong answer backs up the file, standardizes formats, flags duplicates, verifies missing data, and documents changes.'],
            ['entry','technical','typing accuracy','What checks do you do after entering names, dates, and amounts?','A strong answer compares source and screen, checks totals, watches similar names, and confirms date and number formats.'],
            ['all','technical','confidentiality','How do you protect confidential customer or employee information?','A strong answer uses only approved systems, locks the screen, avoids sharing passwords, and reports suspected exposure at once.'],
            ['mid','technical','excel','How would you find why spreadsheet totals do not match the source documents?','A strong answer checks filters, hidden rows, formulas, duplicate entries, and source totals step by step.'],
            ['senior','role','confidentiality','A coworker asks you to share a customer list for personal use. What do you do?','A strong answer refuses, explains privacy rules, and reports the request through the proper channel if policy requires.'],
            ['all','role','typing accuracy','You find two different phone numbers for the same customer. What do you do?','A strong answer checks the source, flags the conflict, follows the update rule, and does not guess which is correct.'],
            ['entry','role','communication','Instructions for a new form are unclear. How do you proceed?','A strong answer rereads guidance, asks a focused question, confirms an example, and notes the answer for next time.'],
            ['mid','role','data analysis','Your manager needs a report by noon but source data arrives late. What do you do?','A strong answer updates the manager early, states what is ready, gives a realistic time, and protects accuracy.'],
            ['senior','role','typing accuracy','How would you train a new data entry clerk to reduce errors?','A strong answer uses clear examples, a checklist, supervised practice, feedback on patterns, and gradual speed goals.'],
            ['all','role','communication','Why should we hire you for this data entry role?','A strong answer links your accuracy habits, confidentiality care, steady pace, and reliability to the needs of this employer.'],
        ],
        'receptionist' => [
            ['all','behavioural','communication','Tell me about yourself and your experience in reception or customer service.','A strong answer gives a brief background, names real front desk or service duties, and shows a calm welcoming manner.'],
            ['entry','behavioural','front desk','Tell me about a time you helped someone who was confused or upset.','A strong answer shows listening, empathy, clear next steps, and follow through without making promises you cannot keep.'],
            ['mid','behavioural','communication','Tell me about a busy day when phones, visitors, and tasks all came at once.','A strong answer explains priorities, polite holding, notes, teamwork, and how nothing important was missed.'],
            ['senior','behavioural','front desk','Tell me about a time you improved how a front desk handled visitors.','A strong answer describes the problem, the simple change, staff agreement, and the honest effect on waiting or confusion.'],
            ['all','behavioural','communication','How do you make a strong first impression at reception?','A strong answer mentions greeting promptly, eye contact, clear speech, tidy desk, and offering help before being asked twice.'],
            ['entry','behavioural','front desk','Describe how you stay polite when someone is rude to you.','A strong answer stays calm, does not argue, sets a respectful boundary, and seeks a supervisor if behaviour continues.'],
            ['all','technical','front desk','How do you answer and transfer phone calls professionally?','A strong answer greets with the organization name, listens, confirms details, transfers correctly, and takes complete messages.'],
            ['mid','technical','front desk','How do you manage appointments, sign in sheets, and visitor badges?','A strong answer checks identity as required, records arrival, notifies the host, and keeps personal details private.'],
            ['senior','technical','communication','How do you train a new receptionist on phone manner and privacy?','A strong answer uses examples, shadowing, a checklist, practice calls, and clear rules on what never to share.'],
            ['entry','technical','front desk','What information should a complete phone message include?','A strong answer includes caller name, number, time, reason, urgency, and who should return the call.'],
            ['all','technical','confidentiality','How do you protect privacy at a busy front desk?','A strong answer lowers voice for sensitive topics, shields screens and papers, verifies identity, and shares only what is needed.'],
            ['mid','technical','excel','How do you keep schedules or visitor logs accurate in a spreadsheet or system?','A strong answer enters details at once, double checks names and times, uses filters carefully, and corrects errors openly.'],
            ['senior','role','de-escalation','A visitor is shouting because their appointment was cancelled. What do you do?','A strong answer stays calm, listens, apologizes for the disruption, offers options, and involves a supervisor or security if safety is at risk.'],
            ['all','role','front desk','A visitor arrives without an appointment and insists on seeing the manager. How do you handle it?','A strong answer greets politely, asks the reason, checks availability, offers a message or booking, and follows visitor policy.'],
            ['entry','role','communication','You do not know the answer to a caller question. What do you say?','A strong answer is honest, offers to find out or transfer, takes contact details, and follows up as promised.'],
            ['mid','role','confidentiality','Someone calls asking whether a named person works here and their schedule. What do you do?','A strong answer follows policy, does not share personal schedule details, and offers to take a message or transfer as allowed.'],
            ['senior','role','front desk','The phone system fails during a busy morning. How do you keep service running?','A strong answer informs the team, uses approved backup contact methods, logs messages, and updates visitors calmly.'],
            ['all','role','communication','Why should we hire you for this receptionist role?','A strong answer connects your welcoming manner, phone skills, organization, and privacy care to the needs of this employer.'],
        ],
        'security-guard' => [
            ['all','behavioural','communication','Tell me about yourself and why you are interested in security work.','A strong answer gives a brief background, shows calm judgement and reliability, and does not claim a licence or certification you do not hold.'],
            ['entry','behavioural','de-escalation','Tell me about a time you stayed calm in a tense situation.','A strong answer explains listening, space, clear words, and seeking help rather than using force or threats.'],
            ['mid','behavioural','incident reporting','Tell me about a time you noticed something unusual and reported it.','A strong answer describes what you observed, who you told, timing, and facts recorded without guessing motives.'],
            ['senior','behavioural','communication','Tell me about a time you guided a team member who wanted to act beyond policy.','A strong answer shows firm calm leadership, reference to policy and law, and a safer observe and report alternative.'],
            ['all','behavioural','de-escalation','How do you handle someone who insults you while you are on duty?','A strong answer stays professional, avoids arguing, creates distance, and reports continued abuse through proper channels.'],
            ['entry','behavioural','communication','Describe how you stay alert during a long quiet shift.','A strong answer mentions patrol routines, checks, notes, breaks as allowed, and avoiding phone distraction.'],
            ['all','technical','incident reporting','What should a clear incident report include?','A strong answer includes date, time, place, people involved, observed facts, actions taken, witnesses, and follow up.'],
            ['mid','technical','de-escalation','What steps do you use to de-escalate a heated argument?','A strong answer uses calm voice, listening, space, simple choices, and calling a supervisor or emergency services when needed.'],
            ['senior','technical','incident reporting','How do you review incident reports for quality and legal risk?','A strong answer checks facts over opinions, clear timelines, policy references, privacy, and missing details before filing.'],
            ['entry','technical','front desk','How do you check visitor access at an entrance?','A strong answer greets politely, verifies authorization as required, signs visitors in, and denies entry calmly when rules require.'],
            ['all','technical','de-escalation','What does observe and report mean in daily security work?','A strong answer means watching carefully, noting details, reporting promptly, and not taking enforcement action beyond authority.'],
            ['mid','technical','communication','How do you use radio or phone updates during an incident?','A strong answer gives location, facts, needs, and updates in short clear messages while keeping sensitive details private.'],
            ['senior','role','de-escalation','A crowd is pushing at an event entrance. How do you respond within policy and law?','A strong answer creates space, gives clear directions, calls for support, protects exits, and avoids force beyond policy and law.'],
            ['all','role','de-escalation','You see a person trying locked doors after hours. What do you do?','A strong answer observes from a safe distance, notes description and time, reports to supervisor, and calls emergency services if a crime is in progress.'],
            ['entry','role','communication','A visitor refuses to show required identification. How do you respond?','A strong answer explains the rule politely, offers alternatives allowed by policy, and involves a supervisor without physical blocking beyond authority.'],
            ['mid','role','incident reporting','After a minor slip and fall, the person says they are fine. What do you record and do?','A strong answer offers help, checks for injury, notifies supervisor, records facts and conditions, and preserves relevant details.'],
            ['senior','role','communication','A client asks you to detain someone for a minor rule breach. What do you do?','A strong answer explains legal and policy limits, observes and reports, and contacts the proper authority instead of unlawful detention.'],
            ['all','role','communication','Why should we hire you for this security guard role?','A strong answer links your calm presence, observation skills, honest reporting, and respect for policy and law to this employer needs.'],
        ],
        ];
        $bank = [];
        foreach ($rows as $track => $items) {
            foreach ($items as $i => $r) {
                $bank[] = [
                    'id' => $track . '-' . ($i + 1),
                    'track' => $track,
                    'level' => $r[0],
                    'type' => $r[1],
                    'topic' => $r[2],
                    'question' => $r[3],
                    'strong' => $r[4],
                    'custom' => 0,
                ];
            }
        }
        return $bank;
    }

    /**
     * Full bank from the option, seeded on first use. Seed questions added
     * in later versions are merged in by id, so new tracks appear without
     * wiping admin-added custom questions.
     */
    public static function all(): array {
        $bank = get_option(self::OPTION, null);
        if (!is_array($bank) || empty($bank)) {
            $bank = self::seed();
            update_option(self::OPTION, $bank, false);
            return $bank;
        }
        $known = [];
        foreach ($bank as $q) {
            if (isset($q['id'])) {
                $known[(string) $q['id']] = true;
            }
        }
        $added = false;
        foreach (self::seed() as $q) {
            if (!isset($known[$q['id']])) {
                $bank[] = $q;
                $added = true;
            }
        }
        if ($added) {
            update_option(self::OPTION, $bank, false);
        }
        return $bank;
    }

    public static function counts(): array {
        $counts = [];
        foreach (self::all() as $q) {
            $counts[$q['track']] = (int) ($counts[$q['track']] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * Pick a mixed set for a session: level match preferred, types rotated
     * so behavioural, technical and role questions all appear.
     */
    public static function pick(string $track, string $level, int $count, array $excludeIds = []): array {
        $pool = [];
        foreach (self::all() as $q) {
            if ($q['track'] !== $track || in_array($q['id'], $excludeIds, true)) {
                continue;
            }
            if ($q['level'] === $level || $q['level'] === 'all') {
                $pool[] = $q;
            }
        }
        if (count($pool) < $count) { // widen to any level in the track
            foreach (self::all() as $q) {
                if ($q['track'] === $track && !in_array($q['id'], $excludeIds, true)
                    && !in_array($q['id'], array_column($pool, 'id'), true)) {
                    $pool[] = $q;
                }
            }
        }
        shuffle($pool);
        $byType = ['behavioural' => [], 'technical' => [], 'role' => []];
        foreach ($pool as $q) {
            $byType[$q['type']][] = $q;
        }
        $picked = [];
        $order = ['behavioural', 'technical', 'role'];
        // Open with a behavioural question when one exists, like real interviews.
        while (count($picked) < $count) {
            $progress = false;
            foreach ($order as $type) {
                if (count($picked) >= $count) {
                    break;
                }
                if (!empty($byType[$type])) {
                    $picked[] = array_shift($byType[$type]);
                    $progress = true;
                }
            }
            if (!$progress) {
                break;
            }
        }
        return $picked;
    }

    /**
     * Next-practice suggestions: unused questions at or below the
     * session level, weak topics first. Senior questions are never
     * suggested to an entry-level candidate.
     */
    public static function suggest(string $track, array $usedIds, array $weakTopics, int $count = 3, string $level = 'entry'): array {
        $rank = ['entry' => 1, 'mid' => 2, 'senior' => 3, 'all' => 0];
        $maxRank = $rank[$level] ?? 1;
        $weak = [];
        $rest = [];
        foreach (self::all() as $q) {
            if ($q['track'] !== $track || in_array($q['id'], $usedIds, true)) {
                continue;
            }
            if (($rank[$q['level']] ?? 0) > $maxRank) {
                continue;
            }
            if (in_array($q['topic'], $weakTopics, true)) {
                $weak[] = $q;
            } else {
                $rest[] = $q;
            }
        }
        shuffle($weak);
        shuffle($rest);
        return array_slice(array_merge($weak, $rest), 0, $count);
    }

    public static function add_custom(array $item): void {
        $bank = self::all();
        $item['id'] = 'custom-' . wp_generate_password(8, false, false);
        $item['custom'] = 1;
        $bank[] = $item;
        update_option(self::OPTION, $bank, false);
    }

    public static function delete_custom(string $id): bool {
        $bank = self::all();
        $kept = [];
        $removed = false;
        foreach ($bank as $q) {
            if ($q['id'] === $id && !empty($q['custom'])) {
                $removed = true;
                continue;
            }
            $kept[] = $q;
        }
        if ($removed) {
            update_option(self::OPTION, $kept, false);
        }
        return $removed;
    }
}
