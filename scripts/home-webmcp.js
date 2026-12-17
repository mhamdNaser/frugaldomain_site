(() => {
  // Only public, localized destinations. Never read forms, cookies or account data.
  const catalog = JSON.parse(document.getElementById("frugal-tool-catalog").textContent);

  const tool = {
    name: "find_frugal_tools",
    description: "Find public Frugal Domain utilities by English or Arabic keyword, or list them all. Returns links in the current site language without navigating.",
    inputSchema: {
      type: "object",
      properties: { query: { type: "string", maxLength: 100, description: "Optional keyword, e.g. image, JSON, تحويل" } },
      additionalProperties: false
    },
    async execute({ query = "" } = {}) {
      const lang = document.documentElement.lang.split("-")[0];
      const prefix = ["ar", "hi", "zh", "tr"].includes(lang) ? "/" + lang : "";
      const words = query.trim().toLowerCase().split(/\s+/);
      const results = catalog.filter(row => {
        const text = row.join(" ").toLowerCase();
        return words.every(word => text.includes(word));
      }).map(([path, en, ar]) => ({
        name: lang === "ar" ? ar : en,
        url: new URL(prefix + "/" + path, location.origin).href
      }));
      return { content: [{ type: "text", text: JSON.stringify(results) }] };
    }
  };
  // Some browser agents expose their API only after the page has started.
  let registered = false;
  async function register() {
    if (registered) return;
    try {
      if (typeof navigator.modelContext?.registerTool === "function") {
        registered = true;
        await navigator.modelContext.registerTool(tool);
      } else if (typeof document.modelContext?.registerTool === "function") {
        registered = true;
        await document.modelContext.registerTool(tool);
      }
    } catch (error) {
      registered = false;
      console.warn("WebMCP tool registration failed", error?.name);
    }
  }

  register();
  document.addEventListener("DOMContentLoaded", register, { once: true });
  window.addEventListener("load", register, { once: true });
  window.addEventListener("pageshow", register, { once: true });
})();
