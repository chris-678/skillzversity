# Build an AI Chat App with FlutterFlow (No Code) — Beginner Tutorial

Narration script. Voice: deep warm male narrator ("Neighbourly Syrup" profile), steady beginner pace (~145 wpm).
Total narration ≈ 2,550 words ≈ 17 minutes. Every UI label matches the verified FlutterFlow build (capture-log.md).

---

## 0:00 — Hook: your finished app

By the end of this video, you'll have your own AI chat app — built with zero code.

No experience needed. If you can click a mouse, you can do this.

Here's the app we're building. You type a message, tap send, and an AI answers you — inside an app you built yourself.

We'll go one small step at a time. I'll explain every word, show you exactly where to click, and pause at checkpoints so you can compare your screen with mine. Let's start.

## Chapter 1 — Create your project

First, we need a project — the folder that holds your app while you build it.

Go to app.flutterflow.io and sign in. On the dashboard, choose "Create blank project".

Name it: AI Chat App - Skillzversity Tutorial. Notice the plain hyphens. Project names can only contain letters, numbers, or hyphens — if you see that error, that's all it means.

Click create. What you'll see: a blank phone screen in the middle, waiting for you.

## Chapter 2 — Tour of the builder

Before we touch anything, learn the room. Three areas matter.

In the middle is the canvas — your phone screen. Everything you build appears here.

On the left is the Widget Tree. A widget is a building block, like a brick. Your app is bricks stacked together: text bricks, button bricks. The Widget Tree is the list of your bricks, in order.

On the right is the Properties panel. Click a brick, and this panel shows its settings — colour, size, words. Click a brick, change its settings. That's the whole game.

## Chapter 3 — Name your app screen

At the top of the phone is a bar called the AppBar — every app has one.

Click the words "Page Title" in the AppBar. In the Properties panel, find the Text field — that's where the words live.

Replace "Page Title" with: AI Chat.

What you'll see: the top of your phone now says "AI Chat". First change done — click a brick, change its settings.

## Chapter 4 — The chat area and the bottom row

A chat screen has two parts: a big area where messages appear, and a row at the bottom where you type.

First, the message area. Click the main Column in the Widget Tree. A Column stacks bricks from top to bottom.

Right-click the Column on the canvas and choose "Insert Widget". Under LAYOUT ELEMENTS, choose ListView — a scrollable list, so messages can grow taller than the screen. In Properties, set its Expansion to fill the vertical space.

Next, insert a Row into the Column. A Row places bricks left to right. This row will hold your typing box and send button, side by side.

What you'll see: a big empty list area, with a thin row underneath. The skeleton is ready.

## Chapter 5 — The typing box and send button

Select the Row, choose "Insert Widget", and under FORM ELEMENTS pick TextField — a box you can type into.

Rename it messageInput in Properties. Names matter: later we'll tell the app "take the words from messageInput", so the name is how the app finds it.

Set its Hint Text to: Ask anything... The hint is the grey helper words shown before you type.

Now insert an IconButton into the Row — a button that shows a picture instead of words. Rename it sendButton. Open the icon picker, search "send", and choose the paper-plane icon.

Checkpoint. Pause here. Your screen should show: "AI Chat" at the top, a big empty area, and a typing box with a send button at the bottom. If yours matches, you're on track.

## Chapter 6 — Give the app a memory

The app looks right, but it can't remember anything. Storage for running apps is called state — the app's short-term memory.

Open State Management, then Local Page State Variables. "Local Page" means this memory belongs to this screen. Click "Add Field".

Name it messages. Type: String — a String is just text, words. Tick "Is List", because we store a list of messages, one after another.

Click Confirm, and make sure you see "messages List of String" saved. Skip Confirm, and the memory slot silently doesn't exist — we'll meet that mistake again later.

## Chapter 7 — Build the AI's message bubble

Now the bubbles. Select the ListView and insert a Row — it holds the AI's bubble on the left.

Inside the Row, insert a Container — an empty box you can colour and shape. Inside the Container, insert a Text brick. Set its words: Hi! I am your AI assistant. Ask me anything.

Shape the bubble in the Container's Properties: Fill Color light grey, Border Radius 16 — radius means how round the corners are — and Max W 280, so long messages wrap instead of stretching across the screen.

Golden beginner lesson: if words look squished against the bubble's edge, set Padding on the Text brick itself to "All (md)". Padding is breathing room inside a box. Container padding alone didn't fix it in our build; Text padding did, instantly.

What you'll see: a soft grey bubble on the left, nicely spaced.

## Chapter 8 — Build your message bubble

Insert a second Row into the ListView. Set its Main Axis Alignment to End — alignment decides where bricks sit; End pushes them right, where your messages belong.

Inside, add a Container and a Text, like before. Text: Hello! What can you help me with? Text Color: white. Container Fill Color: blue, hex 4B39EF for now. Border Radius 16, Max W 280, and Text Padding All (md).

What you'll see: a blue bubble on the right, a grey bubble on the left. It already looks like a real chat.

## Chapter 9 — Make bubbles repeat for every message

Two bubbles is a picture. We need a bubble for every message sent. That's dynamic children — "dynamic" means the app creates them automatically, one per item in your list.

Select the user-bubble Row and open "Generate Dynamic Children". Name the variable message — a variable is a nickname for "the current item". Set its Value to your Page State list, messages.

Click the Text inside, choose "Set from Variable", and bind it to "message item": whatever this message says, show it here.

Classic mistake: bubbles lining up sideways instead of stacking down means generation is on the wrong brick. Fix: wrap the Row in a Column, and generate on the Column. Columns stack downward — exactly what a chat needs.

What you'll see: placeholder bubbles labelled "message item", stacked vertically. They're blank name tags — in the real app, each becomes an actual message.

Checkpoint. Pause here. Grey AI bubble, blue user bubble, placeholders stacking downward. The hard concepts are behind you.

## Chapter 10 — Make the send button work

Click sendButton, open Actions, and "Add Action" under On Tap — "when this is tapped".

Search "Update Page State". Choose messages, set Update Type to "Add to List", and for the value choose Widget State, then messageInput — the words currently typed. In plain English: on tap, add the typed words to the memory list.

Add a second action: "Clear Text Fields/Pin Codes", tick messageInput. That empties the box after sending.

Open the Action Flow Editor to see your recipe: step one, step two.

Now open Test Mode — the lightning icon. Test Mode runs your app like a real phone. Type "Hello AI!" and tap send.

What you'll see: your message as a blue bubble, box cleared. Send two more — they stack. Your app remembers. That's a working chat screen.

## Chapter 11 — Teach the app who said what

Our app remembers messages, but not who sent them — you, or the AI. Each message needs two facts: the words, and the sender.

We package facts in a Data Type — a form with labelled fields, like a contact card.

Create a Data Type called ChatMessage with two fields: text, a String; and isUser, a Boolean. A Boolean is yes-or-no — true or false. isUser true means you sent it. False means the AI did.

Replace the old list with new page state: chatMessages, a list of ChatMessage. When the page loads, seed it — start it — with our two samples: the AI greeting, isUser false; your hello, isUser true.

Why bother? Now one list drives both bubble styles. That's exactly how real chat apps work.

## Chapter 12 — Two bubbles, one list

Inside the dynamic Column, keep two rows: userRow and aiRow. Each gets conditional visibility — "show only when a condition is true".

userRow shows when isUser is true: right-aligned, blue, white text bound to the message's text. aiRow shows when isUser is false: left-aligned, light bubble, dark text.

The app reads each message, checks the sender, and dresses it correctly. One list, two looks.

What you'll see in Test Mode: greeting on the left, your hello on the right — now powered by real data.

## Chapter 13 — Make it beautiful

Polish time. Small details make apps feel trustworthy, and each is one setting.

Theme colours: Primary navy 0B1F4B, Secondary blue 2563EB, background F5F7FA. Hex codes are colour recipes — copy them exactly.

The AppBar becomes navy, white "AI Chat", plus a subtitle: Powered by Skillzversity.

Add sender labels: "You" above your bubbles, "AI" above the AI's. Your bubble: blue 2563EB, radius 18. The AI bubble: white, light border, elevation 2 — it floats slightly above the background.

Add an empty-state line: Ask me anything — try: What can you help me with? The empty state is what users see before anything happens — a friendly nudge beats a blank screen.

The input area: white rounded container, radius 24, TextField hint now "Type a message...", a grey microphone icon, and a circular blue send button, size 44, white paper-plane.

Checkpoint. Pause and compare: navy top bar, labelled bubbles, rounded input, round blue send button. It should look like something you'd download.

## Chapter 14 — The "AI is typing" indicator

Real AIs take a moment to answer. Good apps show they're working.

Create page state isTyping, a Boolean, starting false — "not typing".

Add a small bubble: "AI is typing...", visible only when isTyping is true.

Our send flow will switch it on while the AI thinks, and off when the answer arrives. One Boolean, one bubble — that's all a loading indicator ever is.

## Chapter 15 — Connect the AI

Apps talk to AI services through an API — a doorway. Your app sends a question through it; an answer comes back.

Open the top menu, choose "API Calls", then "Create API Call". Name it AskAI.

Method Type: POST — "I'm sending you something". The API URL is the doorway's address: generativelanguage.googleapis.com, v1beta, model gemini-2.0-flash, generateContent. Copy it exactly from the description — one wrong letter and the door won't open.

Variables tab: add userMessage, type String — the slot your question travels in.

Headers tab — headers are envelope labels. Add x-goog-api-key with value YOUR_GEMINI_API_KEY for now, and Content-Type: application/json. JSON is how apps package data — think labelled boxes.

Body tab — the letter inside the envelope. Choose JSON: contents, parts, text — and drag the userMessage variable into the text slot. Dragging matters: typed text won't connect; the dragged variable will.

Tell FlutterFlow where the answer lives: JSON Path $.candidates[0].content.parts[0].text, output named aiReply. A JSON Path is an address inside the reply — first candidate, first part, the text. That's where Gemini puts its answer.

Click "Add Call". FlutterFlow warns about a placeholder credential — expected. It means the key isn't real yet.

## Chapter 16 — Test the connection (and the error you'll see)

Click "Test API". What you'll see: an error — HTTP 400, invalid API key.

Don't panic. This error proves the doorway works. Your app knocked; Gemini answered "that key isn't real". Without a real key, this is the correct, expected result.

The fix takes thirty seconds, and it's free.

## Chapter 17 — Get your free AI key

Open aistudio.google.com/apikey and sign in with a Google account. Click "Create API key". Google gives you a long secret code — your personal pass to the AI, free for learning and building.

Copy it. In FlutterFlow, replace YOUR_GEMINI_API_KEY with your real key — ideally stored as a private environment value, so the secret stays secret. Never share your key in screenshots or videos. Treat it like a password.

In this tutorial the placeholder stays on screen, so you can follow safely with your own key.

## Chapter 18 — Wire the full send flow

Open sendButton's Action Flow Editor. Seven steps.

One: add a ChatMessage — text from messageInput, isUser true. Your message appears instantly.

Two: Clear Text Fields. Three: set isTyping true — the typing bubble appears.

Four: call AskAI, passing your message as userMessage. The question travels through the doorway.

Five: a conditional — a fork in the road. If the call succeeded, add a ChatMessage with aiReply, isUser false. The AI's answer appears on the left.

Six: if it failed, add a friendly ChatMessage: "Hmm, I couldn't reach the AI. Check your API key and try again." Good apps never crash silently — they explain.

Seven: set isTyping false. The typing bubble disappears.

Add, clear, typing on, ask, answer or explain, typing off. That's the entire brain of a chat app.

## Chapter 19 — The final demo

Open Test Mode. There's our seeded conversation: the AI's greeting, your hello.

Type "Hello AI!" and tap send. Blue bubble. "AI is typing..." And then — the friendly failure bubble. This build still uses the placeholder key, so that failure message is the honest, expected result. It proves the whole flow works end to end.

Now, clearly labelled: with your key added. Same flow, same seven steps — and Gemini's real reply lands in the white AI bubble. The only difference is the key.

Try "What is FlutterFlow?" and "Tell me a short joke." Each message stacks; each reply lands left. You built that.

## The four mistakes every beginner makes

The mistakes section — you'll meet these, and now you'll recognise them.

One: squished bubble text. Fix: Padding on the Text brick, All (md) — not just the Container.

Two: bubbles lining up sideways. Dynamic children were on a Row. Wrap it in a Column; generate there. Chats stack down.

Three: "No matching variables found". Your state field didn't save — Confirm was missed. Reopen State Management, add the field, click Confirm, see it listed.

Four: the invalid-key error. Your app isn't broken — the placeholder is still there. Add your real free key, and the same flow answers.

Four mistakes, four fixes. Every professional has made all of them.

## Recap and your next step

Recap. A chat screen with a memory. Bubbles that know their sender. A polished, branded interface. A typing indicator. A live doorway to Google's Gemini AI. Zero code.

That's the skeleton of every chat app you've ever used — and you built it brick by brick.

Want to go further — real projects, real skills, a portfolio that gets you hired? Skillzversity's no-code and AI training walks this same path with instructors beside you. Link in the description: skillzversity.com.

Tell me in the comments: what app should we build next? Your idea might become the next tutorial.

You did it. Now go build something of your own.
