# Skillzversity Sales Agent v1 proof slice
Live phone app: https://skillzversity.com/agents/ (WordPress admin login required, noindex)
Install: open link on phone, sign in, browser menu, Add to Home screen / Install app.
Agent folder on server: /home/elajremo/sales-agent/agent/ (job-description.md, memory.md, config.json)
Workspace copy: ~/workspace/sales-agent/
Mode: draft-only. Approve marks approved, does not send. Spend US$0. No posting, no Telegram, no external sends.
Morning report draft: reports/morning-report-draft.md (not enabled to send externally)
Next decision: Chris judges phone app, approves/edits/rejects 3 drafts, then decides first real send channel.
Proactive v1.2.0 (2026-12-27): cron every 30 min server-side, study daily 06:00 Toronto, morning brief 07:00 Toronto, Amara noticed feed + unread badge in Chat/Pipeline, web push opt-in in More tab, learning feed with source links and one proposed experiment per session. Approval-first, nothing external sends/posts/spends.
Elite v2.0.0 (2026-12-28): Amara upgraded to Elite Sales and Market Research Agent, maximum internal privileges within guardrails. Full MCP menu plus get_privileges, get_pipeline_analysis, get_market_watchlist, fetch_public_source (allowlisted public sources, citations), propose_experiment approval-first. Panel More tab shows privileges and hard limits. Nothing external sends/posts/spends without Chris exact approval.
