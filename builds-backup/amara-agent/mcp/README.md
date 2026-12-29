# Skillzversity MCP v1 + v2 approval-first
Endpoint: https://skillzversity.com/agents/mcp.php (JSON-RPC 2.0, initialize/tools/list/tools/call, protocol 2024-11-05)
Auth: WordPress admin session, or Bearer token in /home/elajremo/sales-agent/.mcp_token (0600, outside webroot) with X-SV-Agent header. Unauthenticated: 403. Noindex.
Core: /home/elajremo/sales-agent/mcp-core.php (outside webroot). State/log/approvals beside it: mcp-state.json, mcp-log.jsonl, mcp-approvals.json.
Breaker panel: Agents app More tab (mcp-panel.php admin-only): on/off cut switch, Amara/Atlas, tool menu, pending approvals approve/reject, recent calls.
v1 read-only: get_courses, get_student_counts, get_orders, get_traffic, get_tool_usage, search_lessons.
v2 approval-first: draft_email, create_coupon, enrol_student queue pending approval only, executed=false. Execution only after Chris approval tap in panel. Approved draft_email saves draft, still does not send.
Amara chat.php pulls get_traffic/get_orders/get_student_counts through MCP for report questions.
Amara Elite tools (2026-12-28): get_privileges, get_pipeline_analysis (aggregate funnel/segment scores), get_market_watchlist, fetch_public_source (HTTPS allowlist only, cite URL), propose_experiment (approval-first queue, never launches/sends/spends).
