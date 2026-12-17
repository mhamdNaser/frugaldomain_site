(() => {
  const context = document.modelContext ?? navigator.modelContext;
  if (typeof context?.registerTool !== "function") return;

  // Only public, localized destinations. Never read forms, cookies or account data.
  const catalog = [
    ["tools", "Developer tools", "أدوات المطورين"],
    ["forms", "Online forms and surveys", "نماذج واستبيانات"],
    ["IconsGalary", "Icon library", "مكتبة الأيقونات"],
    ["FileConvert", "File converter", "تحويل الملفات"],
    ["ImageConvert", "Image converter", "تحويل الصور"],
    ["AudioConvert", "Audio converter", "تحويل الصوت"],
    ["image-compressor", "Image compressor", "ضغط الصور"],
    ["qr-code-generator", "QR code generator", "إنشاء رمز الاستجابة السريعة"],
    ["json-toolkit", "JSON formatter and validator", "تنسيق وفحص JSON"],
    ["text-diff", "Compare text", "مقارنة النصوص"],
    ["arabic-text", "Arabic text tools", "أدوات النص العربي"],
    ["svg-toolkit", "SVG tools", "أدوات SVG"],
    ["token-calculator", "AI token calculator", "حساب التوكنات"],
    ["cron-builder", "Cron expression builder", "إنشاء جدول المهام"],
    ["favicon-generator", "Favicon generator", "إنشاء أيقونة الموقع"],
    ["vector-editor", "Vector editor", "محرر الرسومات المتجهة"],
    ["code-image", "Code to image", "تحويل الكود إلى صورة"],
    ["jwt-decoder", "JWT decoder", "فك ترميز JWT"],
    ["jsonl-validator", "JSONL validator", "فحص JSONL"],
    ["mock-data", "Mock data generator", "توليد بيانات تجريبية"],
    ["tool-schema", "Tool schema builder", "إنشاء مخطط الأدوات"],
    ["prompt-library", "Prompt library", "مكتبة البرومبتات"],
    ["og-image", "Open Graph image generator", "صور المشاركة"],
    ["spin-wheel", "Spin wheel", "عجلة الحظ"]
  ];

  try {
    context.registerTool({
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
    });
  } catch (error) {
    console.warn("WebMCP tool registration failed", error.name);
  }
})();
