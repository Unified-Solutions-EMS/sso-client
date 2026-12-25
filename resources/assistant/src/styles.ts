/**
 * Shadow-DOM stylesheet. Tokens follow the Unified design system (neutral
 * grays, brand accent, 8px radius, system font); dark mode comes from
 * prefers-color-scheme or the host page's `html.dark` (mirrored onto the
 * host as data-theme).
 */
export const styles = `
:host {
  --ua-bg-base: 255 255 255;
  --ua-bg-subtle: 248 250 252;
  --ua-bg-muted: 241 245 249;
  --ua-surface: 255 255 255;
  --ua-surface-raised: 255 255 255;
  --ua-border: 226 232 240;
  --ua-border-strong: 203 213 225;
  --ua-text: 15 23 42;
  --ua-text-secondary: 71 85 105;
  --ua-text-muted: 100 116 139;
  --ua-on-accent: 255 255 255;
  --ua-launcher: 17 24 39;
  --ua-primary: 37 99 235;
  --ua-primary-hover: 29 78 216;
  --ua-primary-subtle: 239 246 255;
  --ua-success: 22 163 74;
  --ua-success-subtle: 240 253 244;
  --ua-warning: 180 83 9;
  --ua-warning-subtle: 255 251 235;
  --ua-danger: 220 38 38;
  --ua-danger-subtle: 254 242 242;
  --ua-ring: 37 99 235;
  --ua-scrim: 15 23 42;
  --ua-auto-bg: 240 253 250;
  --ua-auto-border: 13 148 136;
  --ua-auto-accent: 17 94 89;
  --ua-auto-tag-bg: 204 251 241;
  --ua-auto-tag-text: 17 94 89;
  --ua-auto-solid: 15 118 110;
  --ua-auto-on-solid: 255 255 255;
  --ua-radius: 0.5rem;
  --ua-radius-lg: 0.75rem;
  --ua-shadow: 0 10px 15px -3px rgb(15 23 42 / 0.10), 0 4px 6px -4px rgb(15 23 42 / 0.05);
  --ua-shadow-sm: 0 1px 2px 0 rgb(15 23 42 / 0.05);
  --ua-fast: 120ms;
  --ua-base: 180ms;
  --ua-ease: cubic-bezier(0.2, 0, 0, 1);
  --ua-font: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  all: initial;
  font-family: var(--ua-font);
  font-size: 14px;
  line-height: 1.45;
  color: rgb(var(--ua-text));
  -webkit-font-smoothing: antialiased;
}
@media (prefers-color-scheme: dark) {
  :host(:not([data-theme="light"])) { ${darkTokens()} }
}
:host([data-theme="dark"]) { ${darkTokens()} }

*, *::before, *::after { box-sizing: border-box; }
button, input, textarea { font: inherit; color: inherit; }
button { cursor: pointer; background: none; border: 0; padding: 0; }
button:disabled { cursor: default; opacity: 0.5; }
p { margin: 0; }
p + p { margin-top: 0.5em; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

:focus-visible { outline: 2px solid rgb(var(--ua-ring)); outline-offset: 2px; }

/* Launcher: a round icon button in the bottom-right corner, 20px in (16px
   under 640px). --ua-lift is how far it was raised to clear a bar pinned to
   the bottom of the viewport (see avoid.ts). */
.launcher {
  position: fixed; right: 20px; bottom: calc(20px + var(--ua-lift, 0px)); z-index: 2147483000;
  display: inline-flex; align-items: center; justify-content: center;
  width: 44px; height: 44px; padding: 0;
  border-radius: 9999px;
  background: rgb(var(--ua-launcher)); color: rgb(var(--ua-on-accent));
  box-shadow: var(--ua-shadow);
  transition: background-color var(--ua-fast) var(--ua-ease), transform var(--ua-fast) var(--ua-ease);
}
.launcher:hover, .launcher:focus-visible { background: rgb(var(--ua-primary)); }
.launcher:active { transform: translateY(1px); }
.launcher[hidden] { display: none; }
.launcher .tip {
  position: absolute; right: calc(100% + 10px); top: 50%; transform: translateY(-50%);
  padding: 4px 8px; border-radius: 6px; white-space: nowrap;
  background: rgb(var(--ua-text)); color: rgb(var(--ua-bg-base));
  font-size: 12px; font-weight: 600; line-height: 1.3;
  opacity: 0; pointer-events: none;
  transition: opacity var(--ua-fast) var(--ua-ease);
}
.launcher:hover .tip, .launcher:focus-visible .tip { opacity: 1; }
@media (max-width: 639px) {
  .launcher { right: 16px; bottom: calc(16px + var(--ua-lift, 0px)); width: 40px; height: 40px; }
}
/* Unseen first-run badge on the launcher */
.launcher .badge {
  position: absolute; top: -4px; right: -4px;
  min-width: 18px; height: 18px; padding: 0 5px;
  display: inline-flex; align-items: center; justify-content: center;
  border-radius: 9999px;
  background: rgb(var(--ua-primary)); color: rgb(var(--ua-on-accent));
  font-size: 11px; font-weight: 600; line-height: 1;
  box-shadow: 0 0 0 2px rgb(var(--ua-bg-base));
}
.launcher .badge[hidden] { display: none; }

/* First-run callout: a speech bubble above the launcher, arrow at the launcher */
.callout {
  position: fixed; right: 20px; bottom: calc(20px + 44px + 14px + var(--ua-lift, 0px)); z-index: 2147483000;
  width: 300px; max-width: calc(100vw - 32px);
  padding: 14px 14px 12px;
  border: 1px solid rgb(var(--ua-border)); border-radius: var(--ua-radius-lg);
  background: rgb(var(--ua-surface-raised)); color: rgb(var(--ua-text));
  box-shadow: var(--ua-shadow);
  opacity: 0; transform: translateY(8px); pointer-events: none;
  transition: opacity var(--ua-base) var(--ua-ease), transform var(--ua-base) var(--ua-ease);
}
.callout.in { opacity: 1; transform: none; pointer-events: auto; }
.callout[hidden] { display: none; }
.callout::after, .callout::before {
  content: ""; position: absolute; top: 100%; right: 14px;
  border: 8px solid transparent; border-top-color: rgb(var(--ua-surface-raised)); border-bottom: 0;
}
.callout::before { border-top-color: rgb(var(--ua-border)); margin-top: 1px; }
/* Pointing at the app's own button instead (opener.ts sets the place and --ua-arrow): below it, or above it with .above */
.callout.anchored { right: auto; transform: translateY(-8px); }
.callout.anchored.above { transform: translateY(8px); }
.callout.anchored.in { transform: none; }
.callout.anchored::after, .callout.anchored::before { right: auto; left: calc(var(--ua-arrow, 50%) - 8px); }
.callout.anchored:not(.above)::after, .callout.anchored:not(.above)::before {
  top: auto; bottom: 100%; margin-top: 0;
  border: 8px solid transparent; border-top: 0; border-bottom-color: rgb(var(--ua-surface-raised));
}
.callout.anchored:not(.above)::before { border-bottom-color: rgb(var(--ua-border)); margin-bottom: 1px; }
.callout-head { display: flex; align-items: flex-start; gap: 8px; }
.callout-title { flex: 1; min-width: 0; font-size: 14px; font-weight: 600; line-height: 1.35; padding-top: 4px; }
.callout .dismiss { flex: none; width: 28px; height: 28px; margin: -4px -6px 0 0; }
.callout-body { margin-top: 6px; font-size: 13px; line-height: 1.45; color: rgb(var(--ua-text-secondary)); }
.callout-actions { margin-top: 12px; display: flex; }
/* What our team wrote: who it is from with the drawer's own tag, the excerpt, and how many more */
.team-callout .callout-title { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
.team-callout .from-name { min-width: 0; overflow-wrap: anywhere; }
.team-callout.automated .tag { background: rgb(var(--ua-auto-tag-bg)); color: rgb(var(--ua-auto-tag-text)); }
.team-callout .callout-body { color: rgb(var(--ua-text)); overflow-wrap: anywhere; }
.callout-more { margin-top: 4px; font-size: 12px; color: rgb(var(--ua-text-secondary)); }
@media (max-width: 639px) {
  .callout { right: 16px; left: 16px; width: auto; bottom: calc(16px + 40px + 14px + var(--ua-lift, 0px)); }
}

/* Drawer */
.scrim {
  position: fixed; inset: 0; z-index: 2147483001;
  background: rgb(var(--ua-scrim) / 0.4);
  opacity: 0; pointer-events: none;
  transition: opacity var(--ua-base) var(--ua-ease);
}
.scrim.open { opacity: 1; pointer-events: auto; }
@media (min-width: 640px) { .scrim { display: none; } }

.drawer {
  position: fixed; top: 0; right: 0; bottom: 0; z-index: 2147483002;
  width: 420px; max-width: 100vw;
  display: flex; flex-direction: column;
  background: rgb(var(--ua-surface));
  border-left: 1px solid rgb(var(--ua-border));
  box-shadow: var(--ua-shadow);
  transform: translateX(100%);
  visibility: hidden;
  transition: transform var(--ua-base) var(--ua-ease), visibility 0s linear var(--ua-base);
}
.drawer.open { transform: none; visibility: visible; transition: transform var(--ua-base) var(--ua-ease); }
@media (max-width: 639px) {
  .drawer { width: 100vw; left: 0; border-left: 0; }
}
@media (prefers-reduced-motion: reduce) {
  .drawer, .scrim, .launcher, .callout, .dots span { transition: none !important; animation: none !important; }
  .callout { transform: none; }
}

.header {
  display: flex; align-items: flex-start; gap: 12px;
  padding: 14px 16px 12px;
  border-bottom: 1px solid rgb(var(--ua-border));
}
.header .title-wrap { flex: 1; min-width: 0; }
.header h2 { margin: 0; font-size: 16px; font-weight: 600; line-height: 1.3; display: flex; align-items: center; gap: 8px; }
.header .subtitle { margin-top: 2px; font-size: 12px; color: rgb(var(--ua-text-secondary)); }
.icon-btn {
  display: inline-flex; align-items: center; justify-content: center;
  width: 32px; height: 32px; border-radius: var(--ua-radius);
  color: rgb(var(--ua-text-secondary));
  transition: background-color var(--ua-fast) var(--ua-ease), color var(--ua-fast) var(--ua-ease);
}
.icon-btn[hidden] { display: none; }
.icon-btn:hover { background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text)); }
.icon-btn[aria-expanded="true"] { background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text)); }

/* Conversations and New conversation: always visible, with their words */
.toolbar {
  display: flex; gap: 8px; padding: 8px 12px;
  border-bottom: 1px solid rgb(var(--ua-border));
  background: rgb(var(--ua-bg-subtle));
}
.tool {
  position: relative; flex: 1 1 0; min-width: 0;
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  min-height: 32px; padding: 0 10px;
  border: 1px solid rgb(var(--ua-border-strong)); border-radius: var(--ua-radius);
  background: rgb(var(--ua-surface)); color: rgb(var(--ua-text));
  font-size: 13px; font-weight: 500; white-space: nowrap;
  transition: background-color var(--ua-fast) var(--ua-ease), border-color var(--ua-fast) var(--ua-ease);
}
.tool svg { flex: none; color: rgb(var(--ua-text-secondary)); }
.tool .tool-label { overflow: hidden; text-overflow: ellipsis; }
.tool:hover:not(:disabled) { background: rgb(var(--ua-bg-muted)); }
.tool[aria-expanded="true"] { background: rgb(var(--ua-primary-subtle)); border-color: rgb(var(--ua-primary)); }
.tool .dot {
  flex: none; width: 8px; height: 8px; border-radius: 9999px;
  background: rgb(var(--ua-primary)); box-shadow: 0 0 0 2px rgb(var(--ua-surface));
}
.tool .dot[hidden] { display: none; }
@media (pointer: coarse) { .tool { min-height: 40px; } }

/* Thin bar under the toolbar: an earlier conversation, or the one this was started from */
.reopened {
  display: flex; flex-direction: column;
  background: rgb(var(--ua-primary-subtle)); color: rgb(var(--ua-text-secondary));
  border-bottom: 1px solid rgb(var(--ua-border));
}
.reopened[hidden] { display: none; }
.context-line {
  display: flex; align-items: center; gap: 6px; width: 100%;
  padding: 6px 16px; font-size: 12px; text-align: left; min-width: 0;
}
.context-line + .context-line { border-top: 1px solid rgb(var(--ua-border)); }
.context-line .context-text { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
.context-line svg { flex: none; color: rgb(var(--ua-primary)); }
button.context-line { color: rgb(var(--ua-text)); font-weight: 500; }
button.context-line .context-text { text-decoration: underline; text-underline-offset: 2px; }
button.context-line:hover { background: rgb(var(--ua-bg-muted) / 0.5); }

/* Everything under the header; the Conversations panel covers it */
.body { position: relative; flex: 1; min-height: 0; display: flex; flex-direction: column; }
.panel {
  position: absolute; left: 0; right: 0; bottom: 0; top: 0;
  display: flex; flex-direction: column;
  background: rgb(var(--ua-surface));
  z-index: 1;
}
.panel[hidden] { display: none; }
.panel-head {
  display: flex; align-items: center; gap: 8px;
  padding: 10px 16px; border-bottom: 1px solid rgb(var(--ua-border));
}
.panel-title { font-size: 14px; font-weight: 600; }
.sound-switch {
  margin-left: auto; display: inline-flex; align-items: center; gap: 8px;
  min-height: 32px; padding: 0 4px; border-radius: var(--ua-radius);
  font-size: 13px; color: rgb(var(--ua-text-secondary));
}
.sound-switch:hover { color: rgb(var(--ua-text)); }
.sound-track {
  position: relative; width: 28px; height: 16px; flex: none; border-radius: 999px;
  background: rgb(var(--ua-border-strong));
  transition: background-color var(--ua-fast) var(--ua-ease);
}
.sound-thumb {
  position: absolute; top: 2px; left: 2px; width: 12px; height: 12px; border-radius: 999px;
  background: rgb(var(--ua-surface));
  transition: transform var(--ua-fast) var(--ua-ease);
}
.sound-switch[aria-checked="true"] .sound-track { background: rgb(var(--ua-primary)); }
.sound-switch[aria-checked="true"] .sound-thumb { transform: translateX(12px); }
.sound-state { min-width: 22px; text-align: left; font-size: 12px; color: rgb(var(--ua-text-muted)); }
.panel-body { flex: 1; overflow-y: auto; padding: 12px 16px 16px; display: flex; flex-direction: column; gap: 12px; background: rgb(var(--ua-bg-subtle)); }
.team-entry { display: flex; flex-direction: column; }
.team-entry[hidden] { display: none; }
.team-entry .talk-to-team { align-self: stretch; }
.team-status { font-size: 13px; color: rgb(var(--ua-text-muted)); text-align: center; padding: 6px 8px; }
.thread-groups { display: flex; flex-direction: column; gap: 14px; }
.thread-group { display: flex; flex-direction: column; gap: 6px; }
.thread-group-title { margin: 0; padding-left: 4px; font-size: 12px; font-weight: 600; color: rgb(var(--ua-text-secondary)); }
.thread-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.thread-meta .tag {
  display: inline-flex; align-items: center; padding: 1px 6px; border-radius: 9999px;
  font-size: 11px; font-weight: 600; line-height: 1.5;
  background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text-secondary));
}
.thread-meta .tag.new-reply { background: rgb(var(--ua-primary)); color: rgb(var(--ua-on-accent)); }
.thread-meta .tag.with-team { background: rgb(var(--ua-primary-subtle)); color: rgb(var(--ua-text)); }
.thread-meta .tag.resolved { background: rgb(var(--ua-success-subtle)); color: rgb(var(--ua-text)); }
.threads { display: flex; flex-direction: column; border: 1px solid rgb(var(--ua-border)); border-radius: var(--ua-radius-lg); overflow: hidden; background: rgb(var(--ua-surface)); }
.threads:empty { display: none; }
.thread {
  display: flex; flex-direction: column; gap: 2px; align-items: flex-start;
  width: 100%; text-align: left; padding: 10px 12px;
  transition: background-color var(--ua-fast) var(--ua-ease);
}
.thread + .thread { border-top: 1px solid rgb(var(--ua-border)); }
.thread:hover:not(:disabled) { background: rgb(var(--ua-bg-muted)); }
.thread:focus-visible { outline-offset: -2px; }
.thread-title { font-size: 14px; font-weight: 500; color: rgb(var(--ua-text)); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
.thread-meta { font-size: 12px; color: rgb(var(--ua-text-muted)); }
.threads-empty { padding: 20px 12px; text-align: center; font-size: 13px; color: rgb(var(--ua-text-muted)); }

/* "Things I can do" pills */
.suggestions { display: flex; flex-direction: column; gap: 8px; width: 100%; }
.suggestions-title { font-size: 12px; font-weight: 500; color: rgb(var(--ua-text-secondary)); padding-left: 4px; }
.pills { display: flex; flex-wrap: wrap; gap: 8px; }
.pill {
  display: inline-flex; align-items: center;
  min-height: 32px; padding: 6px 12px;
  border-radius: 9999px; border: 1px solid rgb(var(--ua-border));
  background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text));
  font-size: 13px; line-height: 1.3; text-align: left;
  transition: border-color var(--ua-fast) var(--ua-ease), background-color var(--ua-fast) var(--ua-ease);
}
.pill:hover:not(:disabled), .pill:focus-visible { border-color: rgb(var(--ua-primary)); }
.pill:active:not(:disabled) { background: rgb(var(--ua-primary-subtle)); }

/* Messages */
.list {
  flex: 1; overflow-y: auto; overscroll-behavior: contain;
  padding: 16px; display: flex; flex-direction: column; gap: 12px;
  background: rgb(var(--ua-bg-subtle));
}
.turn { display: flex; flex-direction: column; gap: 6px; max-width: 100%; }
.turn.user { align-items: flex-end; }
.turn.assistant { align-items: flex-start; }
.bubble {
  max-width: 88%; padding: 10px 12px;
  border-radius: var(--ua-radius-lg);
  font-size: 14px; word-wrap: break-word; overflow-wrap: anywhere;
}
.user .bubble { background: rgb(var(--ua-primary)); color: rgb(var(--ua-on-accent)); border-bottom-right-radius: 4px; }
.assistant .bubble {
  background: rgb(var(--ua-surface)); border: 1px solid rgb(var(--ua-border));
  border-bottom-left-radius: 4px; box-shadow: var(--ua-shadow-sm);
}
.assistant .bubble.error { border-color: rgb(var(--ua-danger) / 0.4); background: rgb(var(--ua-danger-subtle)); color: rgb(var(--ua-danger)); }
.assistant .bubble.info { background: rgb(var(--ua-primary-subtle)); }
/* Walkthrough bubbles: assistant look, a small label above, the step's pills under */
.turn.tour .bubble { color: rgb(var(--ua-text-secondary)); }
.tour-label {
  display: inline-flex; align-items: center; gap: 4px; padding-left: 4px;
  font-size: 11px; font-weight: 500; color: rgb(var(--ua-text-muted));
}
.tour-label svg { color: rgb(var(--ua-primary)); }
.tour-pills { display: flex; flex-wrap: wrap; gap: 8px; max-width: 88%; }
.activity { font-size: 12px; color: rgb(var(--ua-text-muted)); padding-left: 4px; }
.activity div + div { margin-top: 2px; }
.time { font-size: 11px; color: rgb(var(--ua-text-muted)); padding: 0 4px; }
.notice { font-size: 12px; color: rgb(var(--ua-text-secondary)); text-align: center; padding: 2px 8px; }
/* Our team: a teammate's reply, the lines about the conversation, files */
.turn.staff { align-items: flex-start; }
.staff-head { display: flex; align-items: center; gap: 6px; padding-left: 2px; font-size: 12px; color: rgb(var(--ua-text-secondary)); }
.avatar {
  display: inline-flex; align-items: center; justify-content: center; flex: none;
  width: 24px; height: 24px; border-radius: 999px;
  background: rgb(var(--ua-primary)); color: rgb(var(--ua-on-accent));
  font-size: 10px; font-weight: 600; letter-spacing: 0.02em;
}
.staff-name { font-weight: 600; color: rgb(var(--ua-text)); }
.tag {
  font-size: 10px; font-weight: 600; line-height: 1.4; padding: 1px 6px; border-radius: 999px;
  background: rgb(var(--ua-primary-subtle)); color: rgb(var(--ua-primary));
}
.staff .bubble {
  background: rgb(var(--ua-surface)); border: 1px solid rgb(var(--ua-primary) / 0.45);
  border-bottom-left-radius: 4px; box-shadow: var(--ua-shadow-sm);
}
/* Someone else at the agency in a conversation our team merged with this one: their name, a plain bubble, no tag */
.turn.participant { align-items: flex-start; }
.turn.participant .avatar { background: rgb(var(--ua-text-muted)); color: rgb(var(--ua-surface)); }
.turn.participant .bubble { background: rgb(var(--ua-surface)); border: 1px solid rgb(var(--ua-border)); border-bottom-left-radius: 4px; }
/* An automated update sent for our team: its own teal, never the teammate blue */
.turn.staff.automated .avatar { background: rgb(var(--ua-auto-solid)); color: rgb(var(--ua-auto-on-solid)); }
.turn.staff.automated .staff-name { color: rgb(var(--ua-auto-accent)); }
.turn.staff.automated .tag { background: rgb(var(--ua-auto-tag-bg)); color: rgb(var(--ua-auto-tag-text)); }
.turn.staff.automated .bubble { background: rgb(var(--ua-auto-bg)); border: 1px solid rgb(var(--ua-auto-border)); }
.confirm { display: flex; flex-direction: column; gap: 8px; margin-top: 10px; }
.confirm:first-child { margin-top: 0; }
.confirm-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.confirm .btn { min-height: 36px; }
.confirm .btn.yes { background: rgb(var(--ua-auto-solid)); color: rgb(var(--ua-auto-on-solid)); }
.confirm .btn.yes:hover:not(:disabled) { background: rgb(var(--ua-auto-accent)); }
.confirm .btn.not-yet { border-color: rgb(var(--ua-auto-border)); color: rgb(var(--ua-auto-accent)); }
.confirm .btn.not-yet:hover:not(:disabled) { background: rgb(var(--ua-auto-tag-bg)); }
.confirm-said { font-size: 13px; font-weight: 500; color: rgb(var(--ua-auto-accent)); }
.confirm-hint { font-size: 13px; color: rgb(var(--ua-text-secondary)); }
.confirm-error { font-size: 12px; color: rgb(var(--ua-danger)); }
@media (pointer: coarse) {
  .confirm .btn { min-height: 44px; padding: 0 16px; }
}
.system-line { align-self: center; max-width: 88%; font-size: 12px; color: rgb(var(--ua-text-muted)); text-align: center; padding: 2px 8px; }
.typing { align-self: flex-start; font-size: 12px; font-style: italic; color: rgb(var(--ua-text-muted)); padding: 0 4px; }
.typing[hidden] { display: none; }
.attachments { display: flex; flex-wrap: wrap; gap: 6px; max-width: 88%; }
.user .attachments { justify-content: flex-end; }
.file-chip {
  display: inline-flex; align-items: center; gap: 6px; max-width: 100%; min-height: 32px;
  padding: 4px 10px; border: 1px solid rgb(var(--ua-border)); border-radius: 999px;
  background: rgb(var(--ua-surface)); color: rgb(var(--ua-text)); font-size: 12px; text-decoration: none;
}
.file-chip svg { flex: none; color: rgb(var(--ua-text-muted)); }
a.file-chip:hover, a.file-chip:focus-visible { border-color: rgb(var(--ua-primary)); color: rgb(var(--ua-primary)); }
.file-chip .name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 180px; }
.file-chip .size { color: rgb(var(--ua-text-muted)); white-space: nowrap; }
/* Links: in the reply's text, and pages to open as chips under it */
.bubble a { color: rgb(var(--ua-primary)); text-decoration: underline; text-underline-offset: 2px; overflow-wrap: anywhere; }
.bubble a:hover, .bubble a:focus-visible { text-decoration-thickness: 2px; }
.links { display: flex; flex-wrap: wrap; gap: 6px; max-width: 88%; }
.link-chip {
  display: inline-flex; align-items: center; gap: 6px; max-width: 100%; min-height: 32px;
  padding: 4px 10px; border: 1px solid rgb(var(--ua-border)); border-radius: 999px;
  background: rgb(var(--ua-surface)); color: rgb(var(--ua-primary)); font-size: 12px; font-weight: 500; text-decoration: none;
}
.link-chip svg { flex: none; }
.link-chip:hover, .link-chip:focus-visible { border-color: rgb(var(--ua-primary)); background: rgb(var(--ua-primary-subtle)); }
/* A help article our team attached: a button, a step up from a chip */
.link-chip.article {
  gap: 8px; min-height: 40px; padding: 8px 14px; border-radius: 8px;
  border-color: rgb(var(--ua-primary)); background: rgb(var(--ua-surface)); box-shadow: var(--ua-shadow-sm);
  font-size: 13px; font-weight: 600; line-height: 1.3; text-align: left;
}
.link-chip.article .label { min-width: 0; overflow-wrap: anywhere; }
.link-chip.article:hover, .link-chip.article:focus-visible { background: rgb(var(--ua-surface)); box-shadow: 0 0 0 1px rgb(var(--ua-primary)), var(--ua-shadow-sm); }
.pending-files { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.pending-files[hidden] { display: none; }
.team-mode { display: flex; margin-bottom: 8px; }
.team-mode[hidden] { display: none; }
.team-mode .file-chip { padding-right: 2px; border-color: rgb(var(--ua-primary)); color: rgb(var(--ua-primary)); background: rgb(var(--ua-primary-subtle)); }
.team-mode .file-chip svg { color: rgb(var(--ua-primary)); }
.team-mode .remove {
  display: inline-flex; align-items: center; justify-content: center;
  width: 28px; height: 28px; border-radius: 999px; color: rgb(var(--ua-primary));
}
.team-mode .remove:hover { background: rgb(var(--ua-bg-muted)); }
.pending-files .file-chip { padding-right: 2px; }
.pending-files .remove {
  display: inline-flex; align-items: center; justify-content: center;
  width: 28px; height: 28px; border-radius: 999px; color: rgb(var(--ua-text-muted));
}
.pending-files .remove:hover { background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text)); }
/* A message that got no answer: Try again / Dismiss under the error */
.retry-row { display: flex; flex-wrap: wrap; gap: 8px; padding-left: 4px; }
.retry-row .btn { min-height: 44px; }
.turn.failed .checking { margin-top: 2px; }

.waiting { display: inline-flex; align-items: center; gap: 8px; font-size: 12px; color: rgb(var(--ua-text-muted)); padding-left: 4px; }
.dots { display: inline-flex; gap: 3px; }
.dots span { width: 5px; height: 5px; border-radius: 9999px; background: rgb(var(--ua-text-muted)); animation: ua-pulse 1.2s infinite var(--ua-ease); }
.dots span:nth-child(2) { animation-delay: 0.15s; }
.dots span:nth-child(3) { animation-delay: 0.3s; }
@keyframes ua-pulse { 0%, 80%, 100% { opacity: 0.3; } 40% { opacity: 1; } }

/* Action chips */
.chips { display: flex; flex-direction: column; gap: 6px; width: 88%; }
.chip {
  display: flex; align-items: center; gap: 8px;
  padding: 6px 8px 6px 10px;
  border: 1px solid rgb(var(--ua-border)); border-radius: var(--ua-radius);
  background: rgb(var(--ua-surface)); font-size: 12px;
}
.chip .mark { width: 16px; height: 16px; flex: none; color: rgb(var(--ua-success)); }
.chip.undone .mark { color: rgb(var(--ua-text-muted)); }
.chip .text { flex: 1; min-width: 0; }
.chip .text .meta { color: rgb(var(--ua-text-muted)); font-size: 11px; }
.chip.undone .text { text-decoration: line-through; color: rgb(var(--ua-text-muted)); }
.chip .status { color: rgb(var(--ua-text-muted)); font-size: 11px; font-weight: 500; }

/* A file SSO is reading */
.file-turn .chips { width: auto; max-width: 88%; }
.chip.file .dots { flex: none; width: 16px; justify-content: center; }
.chip.file .text > div:first-child { overflow-wrap: anywhere; }
.chip.file.failed { border-color: rgb(var(--ua-danger) / 0.4); background: rgb(var(--ua-danger-subtle)); }
.chip.file.failed .mark { color: rgb(var(--ua-danger)); }
.chip.file.failed .text .meta { color: rgb(var(--ua-danger)); }

/* Buttons */
.btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  min-height: 32px; padding: 0 12px;
  border-radius: var(--ua-radius); font-size: 13px; font-weight: 500;
  border: 1px solid transparent;
  transition: background-color var(--ua-fast) var(--ua-ease), color var(--ua-fast) var(--ua-ease), border-color var(--ua-fast) var(--ua-ease);
}
.btn.sm { min-height: 26px; padding: 0 8px; font-size: 12px; }
.btn.primary { background: rgb(var(--ua-primary)); color: rgb(var(--ua-on-accent)); }
.btn.primary:hover:not(:disabled) { background: rgb(var(--ua-primary-hover)); }
.btn.secondary { background: rgb(var(--ua-surface)); border-color: rgb(var(--ua-border-strong)); color: rgb(var(--ua-text)); }
.btn.secondary:hover:not(:disabled) { background: rgb(var(--ua-bg-muted)); }
.btn.ghost { color: rgb(var(--ua-text-secondary)); }
.btn.ghost:hover:not(:disabled) { background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text)); }

/* Cards (handoff, review) */
.card {
  width: 88%; padding: 12px;
  border: 1px solid rgb(var(--ua-border)); border-radius: var(--ua-radius-lg);
  background: rgb(var(--ua-surface)); box-shadow: var(--ua-shadow-sm);
  display: flex; flex-direction: column; gap: 10px; font-size: 13px;
}
.card .card-title { font-weight: 600; font-size: 14px; }
.card .quote {
  padding: 8px 10px; border-radius: var(--ua-radius);
  background: rgb(var(--ua-bg-muted)); color: rgb(var(--ua-text-secondary)); font-size: 13px;
  white-space: pre-wrap;
}
.card .row-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.card .hint { font-size: 12px; color: rgb(var(--ua-text-muted)); }
.changes { display: flex; flex-direction: column; border: 1px solid rgb(var(--ua-border)); border-radius: var(--ua-radius); overflow: hidden; }
.change { display: flex; gap: 8px; padding: 8px 10px; align-items: flex-start; background: rgb(var(--ua-surface)); }
.change + .change { border-top: 1px solid rgb(var(--ua-border)); }
.change .body { flex: 1; min-width: 0; }
.change .what { font-weight: 500; }
.change .delta { color: rgb(var(--ua-text-secondary)); font-size: 12px; }
.change .why { color: rgb(var(--ua-text-muted)); font-size: 12px; margin-top: 2px; }
.change .care { display: flex; align-items: center; gap: 6px; margin-top: 6px; font-size: 12px; color: rgb(var(--ua-warning)); }
.change .care input { width: 14px; height: 14px; accent-color: rgb(var(--ua-primary)); margin: 0; }
.change.choosing { flex-direction: column; }
.change.choosing .body { width: 100%; }
.choice-block { display: flex; flex-direction: column; gap: 6px; margin-top: 8px; }
.choices { display: flex; flex-direction: column; gap: 6px; }
.choice {
  display: flex; align-items: center; gap: 10px; width: 100%; min-height: 44px; padding: 8px 10px;
  border: 1px solid rgb(var(--ua-border-strong)); border-radius: var(--ua-radius);
  background: rgb(var(--ua-surface)); color: rgb(var(--ua-text)); text-align: left; cursor: pointer;
  transition: background-color var(--ua-fast) var(--ua-ease), border-color var(--ua-fast) var(--ua-ease);
}
.choice:hover:not(:disabled) { background: rgb(var(--ua-bg-muted)); }
.choice[aria-checked="true"] { border-color: rgb(var(--ua-primary)); background: rgb(var(--ua-primary-subtle)); }
.choice:disabled { cursor: default; opacity: 0.7; }
.choice .dot { flex: none; width: 16px; height: 16px; border-radius: 9999px; border: 1.5px solid rgb(var(--ua-border-strong)); background: rgb(var(--ua-surface)); }
.choice[aria-checked="true"] .dot { border-color: rgb(var(--ua-primary)); box-shadow: inset 0 0 0 3px rgb(var(--ua-surface)); background: rgb(var(--ua-primary)); }
.choice-text { display: flex; flex-direction: column; min-width: 0; }
.choice-label { font-weight: 500; overflow-wrap: anywhere; }
.choice-detail { font-size: 12px; color: rgb(var(--ua-text-muted)); }
.leave-out { align-self: flex-start; min-height: 44px; text-decoration: underline; text-underline-offset: 2px; }
.change.busy { opacity: 0.85; }
.choice-status { margin-top: 6px; font-size: 12px; color: rgb(var(--ua-text-secondary)); }
.row-error { margin-top: 6px; font-size: 12px; color: rgb(var(--ua-danger)); }
.still-need { margin-top: 2px; }
.change .remove { color: rgb(var(--ua-text-muted)); }
.change .remove:hover { color: rgb(var(--ua-danger)); }
.card.done { opacity: 0.8; }
.feedback-card { gap: 8px; }
.feedback-card .question { font-weight: 500; color: rgb(var(--ua-text)); }
.feedback-card.answered { opacity: 0.85; }
.rating-card { gap: 10px; }
.rating-card .question { font-weight: 500; color: rgb(var(--ua-text)); line-height: 1.45; }
.rating-card .faces { display: flex; gap: 6px; flex-wrap: wrap; }
.rating-card .face {
  display: inline-flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px;
  min-width: 44px; min-height: 48px; padding: 5px 6px; border-radius: var(--ua-radius);
  border: 1px solid rgb(var(--ua-border)); background: rgb(var(--ua-surface)); cursor: pointer;
  transition: background-color var(--ua-fast) var(--ua-ease), border-color var(--ua-fast) var(--ua-ease);
}
.rating-card .face .emoji { font-size: 22px; line-height: 1; filter: grayscale(0.35); }
.rating-card .face .face-number { font-size: 12px; font-weight: 600; line-height: 1.2; color: rgb(var(--ua-text-secondary)); }
.rating-card .face:hover:not(:disabled) { background: rgb(var(--ua-bg-muted)); }
.rating-card .face[aria-checked="true"] { border-color: rgb(var(--ua-primary)); background: rgb(var(--ua-primary-subtle)); box-shadow: 0 0 0 1px rgb(var(--ua-primary)); }
.rating-card .face[aria-checked="true"] .emoji { filter: none; }
.rating-card .face[aria-checked="true"] .face-number { color: rgb(var(--ua-text)); font-weight: 700; }
.rating-card input {
  width: 100%; min-height: 36px; padding: 6px 10px; font-size: 13px;
  border: 1px solid rgb(var(--ua-border-strong)); border-radius: var(--ua-radius); background: rgb(var(--ua-surface));
}
.rating-card input::placeholder { color: rgb(var(--ua-text-muted)); }
.rating-card input[aria-invalid="true"] { border-color: rgb(var(--ua-danger)); }
.rating-card .field-label { font-size: 12px; font-weight: 500; color: rgb(var(--ua-text-secondary)); margin-bottom: -4px; }
.rating-card .best-times { display: flex; gap: 6px; flex-wrap: wrap; }
.rating-card .best-time {
  min-height: 32px; padding: 0 10px; font-size: 12px; border-radius: 999px; cursor: pointer;
  border: 1px solid rgb(var(--ua-border-strong)); background: rgb(var(--ua-surface)); color: rgb(var(--ua-text));
}
.rating-card .best-time[aria-checked="true"] { border-color: rgb(var(--ua-primary)); background: rgb(var(--ua-primary-subtle)); color: rgb(var(--ua-primary)); font-weight: 500; }
.rating-card .row-error { margin-top: -4px; }
.rating-card.answered { gap: 4px; opacity: 0.9; }
.rating-card .rated-note { font-size: 12px; color: rgb(var(--ua-text-muted)); }
@media (pointer: coarse) {
  .rating-card .btn.sm { min-height: 36px; padding: 0 12px; font-size: 13px; }
  .rating-card .best-time { min-height: 40px; }
}

/* Footer */
/* Above the composer: a closed conversation, or one our team has */
.composer-note { margin: 0 2px 8px; font-size: 12px; line-height: 1.4; color: rgb(var(--ua-text-secondary)); }
.composer-note[hidden] { display: none; }
.composer-note .link.start-new { font-size: inherit; color: rgb(var(--ua-primary)); font-weight: 500; text-decoration: underline; }
.offer-actions { margin-top: 6px; }
.turn .offer-actions { display: flex; gap: 8px; flex-wrap: wrap; }
@media (pointer: coarse) { .offer-actions .btn.sm, .closed-card .btn { min-height: 40px; padding: 0 14px; font-size: 13px; } }
.footer { border-top: 1px solid rgb(var(--ua-border)); padding: 10px 12px 10px; background: rgb(var(--ua-surface)); }
.composer {
  display: flex; align-items: flex-end; gap: 6px;
  border: 1px solid rgb(var(--ua-border-strong)); border-radius: var(--ua-radius-lg);
  background: rgb(var(--ua-surface)); padding: 4px 4px 4px 6px;
  transition: border-color var(--ua-fast) var(--ua-ease), box-shadow var(--ua-fast) var(--ua-ease);
}
.composer:focus-within { border-color: rgb(var(--ua-ring)); box-shadow: 0 0 0 2px rgb(var(--ua-ring) / 0.25); }
.composer textarea {
  flex: 1; resize: none; border: 0; outline: none; background: transparent;
  min-height: 36px; max-height: 140px; padding: 8px 6px; font-size: 14px; line-height: 1.4;
}
.composer textarea::placeholder { color: rgb(var(--ua-text-muted)); }
.composer .icon-btn { flex: none; }
.composer .send { color: rgb(var(--ua-on-accent)); background: rgb(var(--ua-primary)); }
.composer .send:hover:not(:disabled) { background: rgb(var(--ua-primary-hover)); color: rgb(var(--ua-on-accent)); }
.footer-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: 6px; padding: 0 4px; font-size: 11px; color: rgb(var(--ua-text-muted)); }
.footer-links { display: inline-flex; align-items: center; gap: 10px; flex: none; }
.link[hidden] { display: none; }
.link[aria-pressed="true"] { color: rgb(var(--ua-primary)); }
.link { color: rgb(var(--ua-text-secondary)); text-decoration: underline; text-underline-offset: 2px; font-size: 11px; }
.link:hover { color: rgb(var(--ua-text)); }
.card .link.email { font-size: 13px; color: rgb(var(--ua-primary)); }
.upload-name { font-size: 11px; color: rgb(var(--ua-text-secondary)); }
`;

function darkTokens(): string {
    return `
  --ua-bg-base: 2 6 23;
  --ua-bg-subtle: 15 23 42;
  --ua-bg-muted: 30 41 59;
  --ua-surface: 15 23 42;
  --ua-surface-raised: 30 41 59;
  --ua-border: 30 41 59;
  --ua-border-strong: 51 65 85;
  --ua-text: 248 250 252;
  --ua-text-secondary: 203 213 225;
  --ua-text-muted: 148 163 184;
  --ua-primary: 59 130 246;
  --ua-primary-hover: 96 165 250;
  --ua-primary-subtle: 30 58 138;
  --ua-success: 74 222 128;
  --ua-success-subtle: 5 46 22;
  --ua-warning: 251 191 36;
  --ua-warning-subtle: 69 26 3;
  --ua-danger: 248 113 113;
  --ua-danger-subtle: 69 10 10;
  --ua-ring: 96 165 250;
  --ua-scrim: 0 0 0;
  --ua-auto-bg: 4 47 46;
  --ua-auto-border: 20 184 166;
  --ua-auto-accent: 94 234 212;
  --ua-auto-tag-bg: 19 78 74;
  --ua-auto-tag-text: 153 246 228;
  --ua-auto-solid: 45 212 191;
  --ua-auto-on-solid: 4 47 46;
  --ua-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.6), 0 4px 6px -4px rgb(0 0 0 / 0.5);
  --ua-shadow-sm: 0 1px 2px 0 rgb(0 0 0 / 0.4);`;
}
