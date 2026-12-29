# AI Chat App — FlutterFlow Build Capture Log (Phases 1+2)

Project: "AI Chat App - Skillzversity Tutorial" — https://app.flutterflow.io/project/a-i-chat-app-skillzversity-tutorial-woiqyr
Built live in Chris's FlutterFlow account 2026-12-16, verified in Test Mode. 304 captures total (Phase 1: steps 1–252; Phase 2: steps 253–304). Public tutorial: redact avatar header in editor captures, never publish dashboard/AI Studio account regions.

## Final app (verified)
- Theme: Primary navy #0B1F4B, Secondary blue #2563EB, background #F5F7FA.
- AppBar height 76, navy, white title "AI Chat", subtitle "Powered by Skillzversity".
- Empty-state text: "Ask me anything — try: What can you help me with?"
- Bubbles: user blue #2563EB radius 18 maxW 280 white text, "You" label, right; AI white fill border #E0E3E7 radius 18 elevation 2, "AI" label, left.
- Typing indicator "AI is typing..." visible when isTyping true.
- Input: white rounded container radius 24, TextField hint "Type a message...", grey mic icon, circular blue send button (44, radius 30) white paper-plane.
- Data Type ChatMessage {text String, isUser Boolean}. Page state: chatMessages List<ChatMessage>, isTyping Boolean=false.
- On Page Load seeds: AI "Hi! I am your AI assistant. Ask me anything." (isUser=false); user "Hello! What can you help me with?" (isUser=true).
- AskAI: POST https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent; headers x-goog-api-key: YOUR_GEMINI_API_KEY, Content-Type application/json; body {"contents":[{"parts":[{"text":"<userMessage>"}]}]}; JSON Path $.candidates[0].content.parts[0].text → aiReply.
- sendButton On Tap (7 actions): Add ChatMessage(messageInput, true) → Clear Text Fields → isTyping=true → Call AskAI (userMessage = last chatMessages text) → Conditional Succeeded: TRUE add ChatMessage(aiReply,false), FALSE add ChatMessage("Hmm, I couldn't reach the AI. Check your API key and try again.", false) → isTyping=false.
- Test Mode verified: send "Hello AI!" → user bubble → typing indicator → failure bubble (placeholder key, expected). Test API: HTTP 400 invalid key (expected).
- AI Studio: aistudio.google.com/apikey "Create API key" button captured (crop top-right only).
- Project issues: 0 errors; 1 warning (placeholder credential — expected).
- Cleanup: all 5 other projects deleted; only tutorial project remains, editable.

## Teaching beats (condensed from 304 captures)
1. Create blank project; name it (letters/numbers/hyphens only).
2. Tour: canvas, Widget Tree, Properties panel.
3. AppBar title "AI Chat".
4. Add ListView (fills screen) + bottom Row.
5. TextField (rename messageInput, hint) + IconButton (sendButton, paper-plane).
6. Page state: messages list (State Management → Local Page State Variables → Add Field).
7. Build AI bubble: Row > Container (grey/white, radius, max width) > Text; padding lesson (Text padding).
8. Build user bubble: right-aligned Row, blue, white text.
9. Dynamic bubbles: Generate Dynamic Children from the list; bind Text to "message item"; vertical stacking fix (wrap in Column).
10. Send action: Update Page State (Add to List) + Clear Text Fields. Test Mode: messages appear.
11. Data Type ChatMessage (text, isUser) — why: AI vs user bubbles.
12. Rebuild dynamic bubbles with conditional visibility (userRow/aiRow).
13. Theme + UI polish: navy AppBar + subtitle, labels You/AI, empty-state text, input container, circular send, mic icon.
14. Typing indicator + isTyping state.
15. API Calls: create AskAI, POST, Gemini endpoint, headers (x-goog-api-key placeholder), body with userMessage variable, JSON Path → aiReply.
16. Test API: invalid-key error explained (expected without a key).
17. Get a free key: AI Studio → Create API key (show where; viewers paste their own).
18. Wire send flow: add user message → clear → typing on → AskAI → success adds AI reply / failure adds friendly error → typing off.
19. Final Test Mode demo + recap + mistakes section (padding, horizontal bubbles, state not saved, placeholder key) + CTA (Skillzversity no-code training).
