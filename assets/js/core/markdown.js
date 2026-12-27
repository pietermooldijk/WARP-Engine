/* Markdown-Loader für Journal-Posts
   - Liest .md-Dateien mit YAML-ähnlichem Front-Matter
   - Cached Resultate
   - Bietet loadPost(slug) und loadAllPosts() */

import { lang } from "./i18n.js";
import { getConsent } from "./consent.js";

const cache = new Map();
const inflight = new Map();

/**
 * Parst Front-Matter im Stil:
 *   ---
 *   title: Mein Titel
 *   date: 2025-04-12
 *   ---
 *   Body content...
 */
export function parseFrontMatter(text) {
  const match = text.match(/^---\s*\r?\n([\s\S]*?)\r?\n---\s*\r?\n?([\s\S]*)$/);
  if (!match) return { meta: {}, body: text };

  const meta = {};
  const lines = match[1].split(/\r?\n/);
  let currentKey = null;
  let arrayBuffer = null;

  for (const raw of lines) {
    const line = raw.replace(/\s+$/, "");
    if (!line.trim()) continue;

    // Array-Eintrag (- value)
    const arrItem = line.match(/^\s*-\s+(.*)$/);
    if (arrItem && currentKey && Array.isArray(meta[currentKey])) {
      let v = arrItem[1].trim();
      if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
        v = v.slice(1, -1);
      }
      meta[currentKey].push(v);
      continue;
    }

    // key: value oder key:
    const kv = line.match(/^([\w-]+)\s*:\s*(.*)$/);
    if (kv) {
      currentKey = kv[1];
      let val = kv[2].trim();
      if (val === "") {
        meta[currentKey] = [];
      } else {
        if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) {
          val = val.slice(1, -1);
        }
        meta[currentKey] = val;
      }
    }
  }

  return { meta, body: match[2] || "" };
}

function postUrl(slug) {
  return `/data/journal/${lang}/${slug}.md`;
}

function indexUrl() {
  return `/data/journal/${lang}/index.json`;
}

async function fetchPost(slug) {
  const url = postUrl(slug);
  if (cache.has(url)) return cache.get(url);
  if (inflight.has(url)) return inflight.get(url);

  const promise = fetch(url, { cache: "no-cache" })
    .then((r) => {
      if (!r.ok) throw new Error(`Post not found: ${slug} (${r.status})`);
      return r.text();
    })
    .then((text) => {
      const { meta, body } = parseFrontMatter(text);
      const post = { slug, ...meta, body };
      cache.set(url, post);
      inflight.delete(url);
      return post;
    })
    .catch((err) => {
      inflight.delete(url);
      console.warn(`[markdown] ${err.message}`);
      cache.set(url, null);
      return null;
    });

  inflight.set(url, promise);
  return promise;
}

/** Lädt einen einzelnen Post per Slug. */
export async function loadPost(slug) {
  if (!slug) return null;
  return fetchPost(slug);
}

/** Lädt alle Posts (über index.json) und sortiert nach Datum absteigend. */
export async function loadAllPosts() {
  const url = indexUrl();
  let slugs;
  try {
    const r = await fetch(url, { cache: "no-cache" });
    if (!r.ok) throw new Error(`Index missing: ${url}`);
    slugs = await r.json();
  } catch (err) {
    console.warn(`[markdown] ${err.message}`);
    return [];
  }
  if (!Array.isArray(slugs)) return [];

  const posts = await Promise.all(slugs.map(fetchPost));
  const valid = posts.filter((p) => p && p.title);
  valid.sort((a, b) => (b.date || "").localeCompare(a.date || ""));
  return valid;
}

function escapeHtml(str) {
  return String(str)
    .replace(/&/g, "&amp;")
    .replace(/"/g, "&quot;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;");
}

// Bild-Renderer, der den optionalen Titel — ![alt](url "Quelle: ...") —
// statt als HTML title-Tooltip als sichtbare, kleine Quellenangabe unter
// dem Bild ausgibt.
let imageCreditRenderer = null;
function getImageCreditRenderer() {
  if (imageCreditRenderer || typeof window.marked === "undefined") {
    return imageCreditRenderer;
  }
  imageCreditRenderer = new window.marked.Renderer();
  imageCreditRenderer.image = (href, title, text) => {
    const safeSrc = /^\s*(?:javascript|vbscript|data:(?!image\/(?:png|jpeg|webp|gif);base64))/i.test(String(href || ""))
      ? ""
      : escapeHtml(href);
    const img = `<img src="${safeSrc}" alt="${escapeHtml(text || "")}" loading="lazy" />`;
    if (!title) return img;
    return `${img}<span class="gs-journal-post__credit">${escapeHtml(title)}</span>`;
  };
  imageCreditRenderer.link = (href, title, text) => {
    const safeUrl = /^\s*(?:javascript|vbscript|data):/i.test(String(href || "")) ? "#" : escapeHtml(href);
    const tAttr = title ? ` title="${escapeHtml(title)}"` : "";
    return `<a href="${safeUrl}"${tAttr}>${text}</a>`;
  };
  return imageCreditRenderer;
}

/** Markdown → HTML via marked (CDN). Fallback: Plain Paragraphs. Externe Videos strikt nach § 25 TDDDG / DSGVO 2-Klick-Consent! */
function embedVideoParagraphs(html) {
  const hasConsent = getConsent() === "granted";
  const renderConsentGate = (provider, rawUrl) => {
    const safeUrl = escapeHtml(rawUrl);
    const headline = lang === "en" ? `${provider} video blocked for privacy` : `${provider}-Video aus Datenschutzgründen blockiert`;
    const hint = lang === "en"
      ? `No connection is made to ${provider} until you give consent.`
      : `Erst nach deiner Einwilligung wird eine Verbindung zu ${provider} hergestellt.`;
    const btnLbl = lang === "en" ? "Accept & load video" : "Zustimmen & Video laden";
    const extLbl = lang === "en" ? `Open on ${provider} ↗` : `Auf ${provider} öffnen ↗`;
    return `<div class="gs-cb__video-placeholder" style="margin:1.5rem 0;padding:2rem 1.25rem;text-align:center;display:flex;flex-direction:column;align-items:center;gap:0.75rem;">
      <strong>${headline}</strong>
      <span style="font-size:0.9rem;opacity:0.8;">${hint}</span>
      <div style="display:flex;gap:0.75rem;flex-wrap:wrap;justify-content:center;">
        <button type="button" class="btn btn--primary btn--sm" onclick="window.gsConsent&&window.gsConsent.grant()">${btnLbl}</button>
        <a class="btn btn--secondary btn--sm" href="${safeUrl}" target="_blank" rel="noopener noreferrer">${extLbl}</a>
      </div>
    </div>`;
  };
  return String(html || "").replace(
    /<p>(?:<a[^>]*href="(https?:\/\/[^"]+)"[^>]*>[^<]*<\/a>|(https?:\/\/[^\s<]+))<\/p>/gi,
    (full, hrefUrl, plainUrl) => {
      const raw = hrefUrl || plainUrl || "";
      const yt = raw.match(/(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/)|youtu\.be\/)([A-Za-z0-9_-]{6,})/);
      if (yt) {
        if (!hasConsent) return renderConsentGate("YouTube", raw);
        return `<div class="gs-cb__video-wrap" style="margin:1.5rem 0;"><iframe src="https://www.youtube-nocookie.com/embed/${yt[1]}" title="YouTube Video" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>`;
      }
      const vm = raw.match(/(?:player\.)?vimeo\.com\/(?:video\/|channels\/[^/]+\/|groups\/[^/]+\/videos\/)?(\d{6,})(?:\/([A-Za-z0-9]+))?/);
      if (vm) {
        if (!hasConsent) return renderConsentGate("Vimeo", raw);
        const h = vm[2] ? `?h=${encodeURIComponent(vm[2])}` : "";
        return `<div class="gs-cb__video-wrap" style="margin:1.5rem 0;"><iframe src="https://player.vimeo.com/video/${vm[1]}${h}" title="Vimeo Video" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>`;
      }
      return full;
    }
  );
}

export function renderMarkdown(text) {
  if (!text) return "";
  if (typeof window.marked !== "undefined") {
    return embedVideoParagraphs(window.marked.parse(text, {
      gfm: true,
      breaks: false,
      renderer: getImageCreditRenderer(),
    }));
  }
  return embedVideoParagraphs(text
    .split(/\n\n+/)
    .map((p) => `<p>${p.replace(/\n/g, "<br>")}</p>`)
    .join(""));
}
