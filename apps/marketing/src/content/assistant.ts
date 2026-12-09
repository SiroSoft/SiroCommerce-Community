import type { Locale } from "./types";

/**
 * Contact-form strings and the on-page assistant knowledge base.
 * Answers are answer-first and only state facts already published on this
 * landing page (catalog counts, editions, API surface, licence). Anything
 * the assistant cannot verify routes to the live demo or the contact form.
 */

export type ContactStrings = {
  formTitle: string;
  name: string;
  email: string;
  company: string;
  topic: string;
  topics: string[];
  message: string;
  messageHint: string;
  send: string;
  sendingNote: string;
  sentNote: string;
  invalid: string;
  channelsTitle: string;
  demoLabel: string;
  demoCopy: string;
  githubLabel: string;
  githubCopy: string;
  emailLabel: string;
  copyEmail: string;
  copied: string;
};

export const contactStrings: Record<Locale, ContactStrings> = {
  en: {
    formTitle: "Write to the team",
    name: "Your name",
    email: "Work email",
    company: "Company (optional)",
    topic: "Topic",
    topics: ["New store", "Migration", "B2B / marketplace", "Pro edition waitlist", "Partnership", "Other"],
    message: "What are you building?",
    messageHint: "Business model, rough catalog size, providers you need, timezone for a call.",
    send: "Compose email",
    sendingNote: "This static page has no server inbox: the button opens your email app with the message pre-filled. Nothing is sent until you press send there.",
    sentNote: "Your email app should now be open with the message ready. If it did not open, write to us directly:",
    invalid: "Please add your name, a valid email and a short message.",
    channelsTitle: "Other ways in",
    demoLabel: "Live demo",
    demoCopy: "The real storefront, running this codebase in production.",
    githubLabel: "Community on GitHub",
    githubCopy: "Source, releases and issues for the MIT Community edition.",
    emailLabel: "Email",
    copyEmail: "Copy address",
    copied: "Copied",
  },
  vi: {
    formTitle: "Viết cho đội ngũ",
    name: "Họ tên",
    email: "Email công việc",
    company: "Công ty (không bắt buộc)",
    topic: "Chủ đề",
    topics: ["Mở cửa hàng mới", "Chuyển đổi hệ thống", "B2B / marketplace", "Danh sách chờ bản Pro", "Hợp tác", "Khác"],
    message: "Bạn đang xây dựng điều gì?",
    messageHint: "Mô hình kinh doanh, quy mô catalog, nhà cung cấp thanh toán/vận chuyển cần dùng, múi giờ nếu muốn gọi.",
    send: "Soạn email",
    sendingNote: "Trang tĩnh này không có hộp thư máy chủ: nút bấm mở ứng dụng email của bạn với nội dung soạn sẵn. Chưa có gì được gửi cho tới khi bạn bấm gửi ở đó.",
    sentNote: "Ứng dụng email của bạn hẳn đã mở với nội dung sẵn sàng. Nếu không mở, hãy viết trực tiếp tới:",
    invalid: "Vui lòng nhập họ tên, email hợp lệ và nội dung ngắn.",
    channelsTitle: "Kênh khác",
    demoLabel: "Demo trực tiếp",
    demoCopy: "Storefront thật, đang chạy chính codebase này trên production.",
    githubLabel: "Community trên GitHub",
    githubCopy: "Mã nguồn, bản phát hành và issue của bản Community MIT.",
    emailLabel: "Email",
    copyEmail: "Sao chép địa chỉ",
    copied: "Đã sao chép",
  },
  de: {
    formTitle: "An das Team schreiben",
    name: "Ihr Name",
    email: "Geschäftliche E-Mail",
    company: "Firma (optional)",
    topic: "Thema",
    topics: ["Neuer Shop", "Migration", "B2B / Marktplatz", "Pro-Warteliste", "Partnerschaft", "Sonstiges"],
    message: "Was bauen Sie?",
    messageHint: "Geschäftsmodell, ungefähre Kataloggröße, benötigte Anbieter, Zeitzone für ein Gespräch.",
    send: "E-Mail verfassen",
    sendingNote: "Diese statische Seite hat kein Server-Postfach: Der Button öffnet Ihr E-Mail-Programm mit vorbereiteter Nachricht. Gesendet wird erst, wenn Sie dort auf Senden drücken.",
    sentNote: "Ihr E-Mail-Programm sollte jetzt mit der fertigen Nachricht geöffnet sein. Falls nicht, schreiben Sie direkt an:",
    invalid: "Bitte Name, gültige E-Mail und eine kurze Nachricht angeben.",
    channelsTitle: "Weitere Wege",
    demoLabel: "Live-Demo",
    demoCopy: "Der echte Storefront, der diese Codebasis in Produktion betreibt.",
    githubLabel: "Community auf GitHub",
    githubCopy: "Quellcode, Releases und Issues der MIT-Community-Edition.",
    emailLabel: "E-Mail",
    copyEmail: "Adresse kopieren",
    copied: "Kopiert",
  },
  ja: {
    formTitle: "チームへ書く",
    name: "お名前",
    email: "仕事用メール",
    company: "会社名（任意）",
    topic: "トピック",
    topics: ["新規ストア", "移行", "B2B／マーケットプレイス", "Pro版ウェイトリスト", "パートナーシップ", "その他"],
    message: "何を作っていますか？",
    messageHint: "ビジネスモデル、カタログ規模、必要な決済・配送事業者、通話希望のタイムゾーン。",
    send: "メールを作成",
    sendingNote: "この静的ページにはサーバーの受信箱がありません。ボタンを押すと、入力済みのメールがお使いのメールアプリで開きます。そこで送信するまで何も送られません。",
    sentNote: "メールアプリが開き、送信準備ができているはずです。開かない場合は直接こちらへ：",
    invalid: "お名前、有効なメールアドレス、短いメッセージを入力してください。",
    channelsTitle: "その他の窓口",
    demoLabel: "ライブデモ",
    demoCopy: "このコードベースを本番で動かしている実際のストアフロント。",
    githubLabel: "GitHubのCommunity",
    githubCopy: "MIT Community版のソース、リリース、Issue。",
    emailLabel: "メール",
    copyEmail: "アドレスをコピー",
    copied: "コピーしました",
  },
  zh: {
    formTitle: "写信给团队",
    name: "姓名",
    email: "工作邮箱",
    company: "公司（可选）",
    topic: "主题",
    topics: ["新建商店", "系统迁移", "B2B / 平台市场", "Pro 版候补名单", "合作", "其他"],
    message: "您正在构建什么？",
    messageHint: "商业模式、大致目录规模、需要的支付/物流服务商、希望通话的时区。",
    send: "撰写邮件",
    sendingNote: "此静态页面没有服务器收件箱：点击按钮会在您的邮件应用中打开预填好的邮件。在那里按下发送之前，什么都不会发出。",
    sentNote: "您的邮件应用应已打开并备好内容。如未打开，请直接写信至：",
    invalid: "请填写姓名、有效邮箱和简短留言。",
    channelsTitle: "其他渠道",
    demoLabel: "在线演示",
    demoCopy: "真实的店面，正在生产环境运行这套代码。",
    githubLabel: "GitHub 上的 Community",
    githubCopy: "MIT Community 版的源码、发布与 Issue。",
    emailLabel: "邮箱",
    copyEmail: "复制地址",
    copied: "已复制",
  },
};

export type AssistantStrings = {
  open: string;
  title: string;
  subtitle: string;
  placeholder: string;
  send: string;
  close: string;
  greeting: string;
  fallback: string;
  suggestions: string[];
  demoCta: string;
  contactCta: string;
  githubCta: string;
};

export const assistantStrings: Record<Locale, AssistantStrings> = {
  en: {
    open: "Ask about SiroCommerce",
    title: "SiroCommerce assistant",
    subtitle: "Answers from this page's published facts. No sales script.",
    placeholder: "Ask about price, plugins, API, demo…",
    send: "Send",
    close: "Close assistant",
    greeting: "Hello. Ask me about editions, price, plugins, themes, the API or the live demo.",
    fallback: "I only answer from facts published on this page, and I do not have that one. The live demo shows the real product, or write to the team and a person will answer.",
    suggestions: ["Is it free?", "How many plugins are there?", "Can I see a demo?", "Is Pro on sale?"],
    demoCta: "Open live demo",
    contactCta: "Contact the team",
    githubCta: "Community on GitHub",
  },
  vi: {
    open: "Hỏi về SiroCommerce",
    title: "Trợ lý SiroCommerce",
    subtitle: "Trả lời từ sự thật đã công bố trên trang này. Không kịch bản bán hàng.",
    placeholder: "Hỏi về giá, plugin, API, demo…",
    send: "Gửi",
    close: "Đóng trợ lý",
    greeting: "Xin chào. Hãy hỏi tôi về các bản, giá, plugin, theme, API hoặc demo trực tiếp.",
    fallback: "Tôi chỉ trả lời từ sự thật đã công bố trên trang này, và câu này tôi chưa có. Demo trực tiếp cho thấy sản phẩm thật, hoặc viết cho đội ngũ để người thật trả lời.",
    suggestions: ["Có miễn phí không?", "Có bao nhiêu plugin?", "Xem demo ở đâu?", "Bản Pro đã bán chưa?"],
    demoCta: "Mở demo trực tiếp",
    contactCta: "Liên hệ đội ngũ",
    githubCta: "Community trên GitHub",
  },
  de: {
    open: "Zu SiroCommerce fragen",
    title: "SiroCommerce-Assistent",
    subtitle: "Antworten aus den auf dieser Seite veröffentlichten Fakten. Kein Verkaufsskript.",
    placeholder: "Fragen zu Preis, Plugins, API, Demo…",
    send: "Senden",
    close: "Assistent schließen",
    greeting: "Hallo. Fragen Sie mich zu Editionen, Preis, Plugins, Themes, API oder Live-Demo.",
    fallback: "Ich antworte nur aus den auf dieser Seite veröffentlichten Fakten, und diese habe ich nicht. Die Live-Demo zeigt das echte Produkt, oder schreiben Sie dem Team — ein Mensch antwortet.",
    suggestions: ["Ist es kostenlos?", "Wie viele Plugins gibt es?", "Kann ich eine Demo sehen?", "Ist Pro im Verkauf?"],
    demoCta: "Live-Demo öffnen",
    contactCta: "Team kontaktieren",
    githubCta: "Community auf GitHub",
  },
  ja: {
    open: "SiroCommerceについて聞く",
    title: "SiroCommerceアシスタント",
    subtitle: "このページで公開されている事実から回答します。営業トークはありません。",
    placeholder: "価格、プラグイン、API、デモについて質問…",
    send: "送信",
    close: "アシスタントを閉じる",
    greeting: "こんにちは。エディション、価格、プラグイン、テーマ、API、ライブデモについて聞いてください。",
    fallback: "このページで公開されている事実からのみ回答しており、その情報は持っていません。ライブデモで実物をご覧いただくか、チームへ書いていただければ人が回答します。",
    suggestions: ["無料ですか？", "プラグインはいくつありますか？", "デモを見られますか？", "Pro版は販売中ですか？"],
    demoCta: "ライブデモを開く",
    contactCta: "チームに連絡",
    githubCta: "GitHubのCommunity",
  },
  zh: {
    open: "咨询 SiroCommerce",
    title: "SiroCommerce 助手",
    subtitle: "仅根据本页已公布的事实回答。没有销售话术。",
    placeholder: "询问价格、插件、API、演示…",
    send: "发送",
    close: "关闭助手",
    greeting: "您好。可以问我版本、价格、插件、主题、API 或在线演示。",
    fallback: "我只根据本页已公布的事实回答，这个问题我没有答案。在线演示可看到真实产品，或写信给团队，由真人回复。",
    suggestions: ["免费吗？", "有多少插件？", "可以看演示吗？", "Pro 版在售吗？"],
    demoCta: "打开在线演示",
    contactCta: "联系团队",
    githubCta: "GitHub 上的 Community",
  },
};

export type Intent = {
  id: string;
  keywords: string[];
  answers: Record<Locale, string>;
  links?: Array<"demo" | "contact" | "github">;
};

/** Keywords are matched after lower-casing and stripping diacritics. */
export const intents: Intent[] = [
  {
    id: "why-choose",
    keywords: ["why choose", "why siro", "compare", "comparison", "versus", " vs ", "alternative", "shopify alternative", "vi sao chon", "so sanh", "khac gi", "warum", "vergleich", "alternative zu", "なぜ選ぶ", "比較", "代替", "为什么选择", "对比", "替代"],
    answers: {
      en: "Choose SiroCommerce for ownership without giving up depth: MIT self-hosting, no per-order platform fee or revenue tier, D2C + B2B + marketplace-lite + subscriptions in one free core, 48 free first-party plugins, Vietnamese payment/shipping rails in the code, and an 879-operation OpenAPI. Hosted SaaS still wins on zero-ops and app ecosystems.",
      vi: "Chọn SiroCommerce vì quyền sở hữu mà không mất độ sâu: self-host MIT, không phí nền tảng theo đơn hay bậc doanh thu, D2C + B2B + marketplace-lite + subscription trong một lõi miễn phí, 48 plugin first-party miễn phí, cổng thanh toán/vận chuyển Việt Nam trong mã nguồn, OpenAPI 879 operation. SaaS hosted vẫn thắng ở khoản không vận hành và hệ sinh thái app.",
      de: "SiroCommerce wählen Sie für Eigentum ohne Tiefenverlust: MIT-Self-Hosting, keine Plattformgebühr pro Bestellung und keine Umsatzstufe, D2C + B2B + Marketplace-Lite + Abonnements in einem kostenlosen Kern, 48 kostenlose First-Party-Plugins, vietnamesische Payment-/Versand-Rails im Code, OpenAPI mit 879 Operationen. Gehostetes SaaS gewinnt weiter bei Zero-Ops und App-Ökosystemen.",
      ja: "SiroCommerceは、深さを失わずに所有できる点で選ばれます。MITセルフホスト、注文ごとのプラットフォーム手数料や売上段階なし、D2C＋B2B＋マーケットプレイスLite＋サブスクリプションをひとつの無料コアに、無料ファーストパーティプラグイン48点、ベトナムの決済・配送レールをコードに、879オペレーションのOpenAPI。ホスト型SaaSは運用ゼロとアプリ生態系で依然勝ちます。",
      zh: "选择 SiroCommerce 是因为能拥有而不失深度：MIT 自托管、无按单平台费与营收档位，D2C + B2B + 轻量多商户 + 订阅在一个免费核心里，48 个免费第一方插件，越南支付/物流通道在代码中，879 个操作的 OpenAPI。托管 SaaS 仍赢在零运维与应用生态。",
    },
    links: ["demo", "github"],
  },
  {
    id: "not-fit",
    keywords: ["not for", "limitations", "when not", "drawback", "downside", "khong nen", "han che", "nhuoc diem", "nachteil", "grenzen", "限界", "欠点", "缺点", "不适合", "限制"],
    answers: {
      en: "Honestly, pick something else if you want hosted zero-ops commerce, if your sales depend today on Amazon/eBay/TikTok Shop connectors (not shipped yet), if you need a niche app from a marketplace of thousands, or if you need a named SLA and 24/7 support today — Pro is still in development.",
      vi: "Nói thẳng: hãy chọn nền tảng khác nếu bạn muốn commerce hosted không vận hành, nếu doanh số hôm nay phụ thuộc connector Amazon/eBay/TikTok Shop (chưa phát hành), nếu cần app ngách từ marketplace hàng nghìn app, hoặc cần SLA nêu tên và hỗ trợ 24/7 ngay hôm nay — bản Pro còn đang phát triển.",
      de: "Ehrlich: Wählen Sie etwas anderes, wenn Sie gehosteten Zero-Ops-Commerce wollen, wenn Ihre Umsätze heute von Amazon-/eBay-/TikTok-Shop-Connectoren abhängen (noch nicht ausgeliefert), wenn Sie eine Nischen-App aus einem Marktplatz mit tausenden Apps brauchen oder heute eine benannte SLA mit 24/7-Support — Pro ist noch in Entwicklung.",
      ja: "正直に言うと、ホスト型で運用ゼロのECが欲しい場合、現在の売上がAmazon／eBay／TikTok Shopコネクターに依存している場合（未提供）、数千のアプリ市場からニッチなアプリが必要な場合、名前入りのSLAと24時間サポートが今日必要な場合は、他を選んでください。Proはまだ開発中です。",
      zh: "坦率说：如果你想要托管零运维电商、今天的销售依赖 Amazon/eBay/TikTok Shop 连接器（尚未发布）、需要千级应用市场里的利基应用，或今天就需要具名 SLA 与 24/7 支持，请选别的——Pro 仍在开发中。",
    },
    links: ["contact"],
  },
  {
    id: "price",
    keywords: ["free", "price", "cost", "pricing", "mien phi", "gia", "chi phi", "kostenlos", "preis", "kosten", "無料", "価格", "料金", "免费", "价格", "费用", "多少钱"],
    answers: {
      en: "Community is free: MIT-licensed and self-hosted, with no per-order platform fee. Your real costs are infrastructure, payment/shipping provider fees under your own contracts, and engineering time. The packaged Pro edition is not on sale yet.",
      vi: "Bản Community miễn phí: giấy phép MIT, tự host, không phí nền tảng theo đơn. Chi phí thật là hạ tầng, phí nhà cung cấp thanh toán/vận chuyển theo hợp đồng của bạn, và thời gian kỹ thuật. Bản Pro đóng gói chưa bán.",
      de: "Community ist kostenlos: MIT-lizenziert, selbst gehostet, ohne Plattformgebühr pro Bestellung. Echte Kosten sind Infrastruktur, Anbietergebühren unter Ihren eigenen Verträgen und Engineering-Zeit. Die paketierte Pro-Edition ist noch nicht im Verkauf.",
      ja: "Communityは無料です。MITライセンスでセルフホストでき、注文ごとのプラットフォーム手数料はありません。実際の費用はインフラ、自社契約の決済・配送手数料、開発時間です。パッケージ版Proはまだ販売していません。",
      zh: "Community 免费：MIT 许可、自托管、无按单平台费。真实成本是基础设施、自有合同下的支付/物流费用，以及工程时间。打包的 Pro 版尚未出售。",
    },
    links: ["github", "contact"],
  },
  {
    id: "pro",
    keywords: ["pro", "enterprise", "sso", "sla", "waitlist", "danh sach cho", "warteliste", "ウェイトリスト", "候补"],
    answers: {
      en: "Pro is in development and not on sale. Planned scope includes packaged multi-store theming, licensing/entitlements, SSO/SAML, audit export, managed AI, priority support and SLA. Join the waitlist through the contact form and we will write when it ships.",
      vi: "Bản Pro đang phát triển, chưa bán. Phạm vi dự kiến gồm theme đa cửa hàng đóng gói, license/entitlement, SSO/SAML, xuất audit, AI quản lý, hỗ trợ ưu tiên và SLA. Đăng ký danh sách chờ qua form liên hệ, chúng tôi sẽ viết khi phát hành.",
      de: "Pro ist in Entwicklung und nicht im Verkauf. Geplant sind paketiertes Multi-Store-Theming, Lizenz/Entitlement, SSO/SAML, Audit-Export, Managed AI, priorisierter Support und SLA. Tragen Sie sich über das Kontaktformular in die Warteliste ein.",
      ja: "Proは開発中で、まだ販売していません。予定範囲はマルチストアテーマのパッケージ化、ライセンス／権限、SSO/SAML、監査エクスポート、マネージドAI、優先サポート、SLAです。お問い合わせフォームからウェイトリストにご登録ください。",
      zh: "Pro 正在开发中，尚未出售。计划范围包括打包的多店主题、许可/权益、SSO/SAML、审计导出、托管 AI、优先支持与 SLA。可通过联系表单加入候补名单。",
    },
    links: ["contact"],
  },
  {
    id: "demo",
    keywords: ["demo", "try", "xem thu", "dung thu", "ausprobieren", "デモ", "演示", "试用"],
    answers: {
      en: "The live demo at ecommerce.sirophp.com is the real storefront running this codebase in production — browse, search, open a product, start a checkout.",
      vi: "Demo trực tiếp tại ecommerce.sirophp.com là storefront thật đang chạy chính codebase này trên production — duyệt, tìm kiếm, mở sản phẩm, bắt đầu thanh toán.",
      de: "Die Live-Demo unter ecommerce.sirophp.com ist der echte Storefront, der diese Codebasis in Produktion betreibt — stöbern, suchen, Produkt öffnen, Checkout starten.",
      ja: "ecommerce.sirophp.com のライブデモは、このコードベースを本番で動かしている実際のストアフロントです。閲覧、検索、商品ページ、チェックアウト開始まで試せます。",
      zh: "ecommerce.sirophp.com 的在线演示是正在生产环境运行这套代码的真实店面——可浏览、搜索、打开商品、开始结账。",
    },
    links: ["demo"],
  },
  {
    id: "install",
    keywords: ["install", "download", "setup", "self-host", "self host", "cai dat", "tai ve", "tu host", "installieren", "herunterladen", "インストール", "ダウンロード", "安装", "下载", "自托管"],
    answers: {
      en: "Install Community yourself: clone the Community repository on GitHub and self-host under MIT. Your server, your data, upgrade at your own pace. There is no required SiroCommerce cloud.",
      vi: "Tự cài bản Community: clone repo Community trên GitHub và tự host theo MIT. Máy chủ của bạn, dữ liệu của bạn, nâng cấp theo nhịp của bạn. Không bắt buộc dùng cloud của SiroCommerce.",
      de: "Installieren Sie Community selbst: Community-Repository auf GitHub klonen und unter MIT selbst hosten. Ihr Server, Ihre Daten, Updates im eigenen Tempo. Keine verpflichtende SiroCommerce-Cloud.",
      ja: "Communityは自分でインストールできます。GitHubのCommunityリポジトリをクローンし、MITでセルフホストしてください。サーバーもデータも自社のもの、アップグレードも自社のペースで。必須のクラウドはありません。",
      zh: "自行安装 Community：克隆 GitHub 上的 Community 仓库，按 MIT 自托管。您的服务器、您的数据、按自己的节奏升级。没有强制的 SiroCommerce 云。",
    },
    links: ["github", "demo"],
  },
  {
    id: "plugins",
    keywords: ["plugin", "extension", "addon", "add-on", "marketplace catalog", "tien ich", "mo rong", "プラグイン", "拡張", "插件", "扩展"],
    answers: {
      en: "The merged catalog lists 52 plugins and 5 themes with Free / Pro / Planned badges — 49 plugins published, 3 planned. Planned items are labelled as planned, not sold as available. Use the marketplace filter above to search by name.",
      vi: "Catalog đã merge liệt kê 52 plugin và 5 theme với nhãn Free / Pro / Planned — 49 plugin đã phát hành, 3 đang dự kiến. Mục dự kiến được ghi rõ là dự kiến, không bán như đã có. Dùng bộ lọc marketplace ở trên để tìm theo tên.",
      de: "Der gemergte Katalog listet 52 Plugins und 5 Themes mit Free-/Pro-/Planned-Badges — 49 Plugins veröffentlicht, 3 geplant. Geplante Einträge sind als geplant gekennzeichnet. Nutzen Sie den Marketplace-Filter oben zur Namenssuche.",
      ja: "マージ済みカタログには、Free／Pro／Plannedバッジ付きで52のプラグインと5つのテーマが載っています。公開済みプラグイン49、予定3。予定のものは予定と明記しています。上のマーケットプレイスフィルターで名前検索できます。",
      zh: "已合并目录列出 52 个插件和 5 个主题，带 Free / Pro / Planned 徽章——49 个插件已发布，3 个计划中。计划项明确标注，不冒充已可用。可用上方市场筛选按名称搜索。",
    },
  },
  {
    id: "themes",
    keywords: ["theme", "template", "design preset", "giao dien", "mau", "テーマ", "主题", "模板"],
    answers: {
      en: "There are 5 themes in the catalog and 18 industry presets (fashion, beauty, pharmacy, food & drink, electronics, B2B and more), so a store starts from a sector-shaped catalog instead of a blank page.",
      vi: "Catalog có 5 theme và 18 preset ngành hàng (thời trang, làm đẹp, nhà thuốc, ăn uống, điện tử, B2B và hơn nữa), để cửa hàng bắt đầu từ catalog đúng ngành thay vì trang trắng.",
      de: "Der Katalog enthält 5 Themes und 18 Branchen-Presets (Mode, Beauty, Apotheke, Food & Getränke, Elektronik, B2B und mehr), damit ein Shop mit branchengerechtem Katalog startet statt mit leerer Seite.",
      ja: "カタログには5つのテーマと18の業種プリセット（ファッション、ビューティー、薬局、飲食、家電、B2Bなど）があり、白紙ではなく業種に合ったカタログから始められます。",
      zh: "目录中有 5 个主题和 18 个行业预设（时尚、美妆、药房、餐饮、电子、B2B 等），商店可从贴合行业的目录起步，而不是空白页。",
    },
  },
  {
    id: "api",
    keywords: ["api", "openapi", "headless", "integration", "tich hop", "連携", "集成", "接口"],
    answers: {
      en: "The backend is API-first: a REST/OpenAPI contract with 879 operations across 749 paths, used by the storefront, the admin app and your own integrations. The admin includes an API reference with try-it-out against your session.",
      vi: "Backend là API-first: hợp đồng REST/OpenAPI với 879 operation trên 749 path, dùng bởi storefront, admin và tích hợp của bạn. Admin có trang tham chiếu API với try-it-out theo phiên đăng nhập của bạn.",
      de: "Das Backend ist API-first: ein REST/OpenAPI-Vertrag mit 879 Operationen auf 749 Pfaden, genutzt von Storefront, Admin-App und Ihren Integrationen. Die Admin-App enthält eine API-Referenz mit Try-it-out über Ihre Sitzung.",
      ja: "バックエンドはAPIファーストです。749パス・879オペレーションのREST/OpenAPI契約を、ストアフロント、管理画面、自社連携が使います。管理画面にはセッションで試せるAPIリファレンスがあります。",
      zh: "后端是 API 优先：REST/OpenAPI 契约包含 749 条路径、879 个操作，供店面、管理端和您的集成使用。管理端内置可基于会话试调的 API 参考。",
    },
    links: ["demo"],
  },
  {
    id: "payments",
    keywords: ["payment", "pay", "vnpay", "momo", "stripe", "paypal", "cod", "thanh toan", "zahlung", "決済", "支付", "付款"],
    answers: {
      en: "Payments in the codebase: cash on delivery, bank transfer, VNPay, MoMo, Stripe and PayPal. Each activates with your own merchant credentials — money settles to your accounts, not ours.",
      vi: "Thanh toán trong codebase: COD, chuyển khoản, VNPay, MoMo, Stripe và PayPal. Mỗi cổng kích hoạt bằng thông tin merchant của bạn — tiền về tài khoản của bạn, không qua chúng tôi.",
      de: "Zahlungen im Code: Nachnahme, Überweisung, VNPay, MoMo, Stripe und PayPal. Jede aktiviert sich mit Ihren Händler-Zugangsdaten — das Geld landet auf Ihren Konten, nicht unseren.",
      ja: "コードにある決済：代引き、銀行振込、VNPay、MoMo、Stripe、PayPal。各加盟店の認証情報で有効化し、売上は自社口座に入ります。",
      zh: "代码中的支付方式：货到付款、银行转账、VNPay、MoMo、Stripe 与 PayPal。均以您自己的商户凭证激活——款项进入您的账户。",
    },
  },
  {
    id: "shipping",
    keywords: ["shipping", "delivery", "ghn", "dhl", "viettel", "van chuyen", "giao hang", "versand", "配送", "物流", "快递"],
    answers: {
      en: "Shipping integrations include GHN, Viettel Post and DHL, plus click-and-collect with pickup points. Carrier contracts stay yours.",
      vi: "Tích hợp vận chuyển gồm GHN, Viettel Post và DHL, cùng click-and-collect với điểm nhận hàng. Hợp đồng hãng vận chuyển là của bạn.",
      de: "Versandintegrationen: GHN, Viettel Post und DHL, plus Click-and-Collect mit Abholpunkten. Die Carrier-Verträge bleiben Ihre.",
      ja: "配送連携はGHN、Viettel Post、DHLに、受け取りポイント付きクリック＆コレクト。配送契約は自社のままです。",
      zh: "物流集成包括 GHN、Viettel Post 与 DHL，以及带自提点的线上下单门店自提。承运合同仍归您所有。",
    },
  },
  {
    id: "b2b",
    keywords: ["b2b", "wholesale", "quote", "price list", "ban si", "bao gia", "grosshandel", "卸売", "批发", "报价"],
    answers: {
      en: "Yes, D2C and B2B run on one catalog: companies, price lists, quotes and approvals sit next to retail checkout, while store/channel scope keeps catalogs, pricing and themes separate where needed.",
      vi: "Có, D2C và B2B chạy trên một catalog: công ty, bảng giá, báo giá và phê duyệt nằm cạnh thanh toán bán lẻ, còn phạm vi store/channel giữ catalog, giá và theme tách biệt khi cần.",
      de: "Ja, D2C und B2B laufen auf einem Katalog: Firmen, Preislisten, Angebote und Freigaben neben dem Retail-Checkout; Store-/Channel-Scope trennt Kataloge, Preise und Themes, wo nötig.",
      ja: "はい。D2CとB2Bはひとつのカタログで動きます。企業、価格表、見積もり、承認が小売チェックアウトの隣にあり、ストア／チャネル範囲が必要に応じてカタログ・価格・テーマを分けます。",
      zh: "可以，D2C 与 B2B 共用一个目录：企业、价目表、报价与审批与零售结账并存，店铺/渠道范围在需要时分隔目录、定价与主题。",
    },
  },
  {
    id: "marketplace-model",
    keywords: ["multi-vendor", "multivendor", "vendor", "commission", "payout", "san thuong mai", "nhieu nha ban", "marktplatz", "マーケットプレイス", "多商户", "平台市场"],
    answers: {
      en: "Marketplace support is 'lite': vendors, commissions and payouts on one core. It is not a full multi-vendor suite, and the page labels that limit instead of burying it.",
      vi: "Hỗ trợ marketplace ở mức 'lite': nhà bán, hoa hồng và chi trả trên một lõi. Đây chưa phải bộ multi-vendor đầy đủ, và trang ghi rõ giới hạn đó thay vì giấu đi.",
      de: "Marktplatz-Support ist 'lite': Händler, Provisionen und Auszahlungen auf einem Kern. Keine vollständige Multi-Vendor-Suite — die Seite benennt diese Grenze offen.",
      ja: "マーケットプレイス対応は「Lite」です。出店者、手数料、支払いをひとつのコアで。完全なマルチベンダー一式ではなく、その限界をページに明記しています。",
      zh: "平台市场支持为“Lite”：商家、佣金与结算在同一核心上。它不是完整的多商户套件，页面也明确标注了这一限制。",
    },
  },
  {
    id: "migration",
    keywords: ["migrate", "migration", "shopify", "woocommerce", "bagisto", "magento", "chuyen doi", "chuyen tu", "移行", "迁移", "搬家"],
    answers: {
      en: "Catalog, customers and orders can be imported through the API and admin importers; redirects and SEO mapping need a plan per store. We scope migrations honestly by email rather than promise a one-click move untested on your data.",
      vi: "Catalog, khách hàng và đơn hàng nhập được qua API và trình nhập trong admin; redirect và ánh xạ SEO cần kế hoạch theo từng cửa hàng. Chúng tôi định phạm vi chuyển đổi thẳng thắn qua email thay vì hứa một cú nhấp chưa kiểm chứng trên dữ liệu của bạn.",
      de: "Katalog, Kunden und Bestellungen lassen sich über API und Admin-Importer übernehmen; Redirects und SEO-Mapping brauchen einen Plan pro Shop. Wir skizzieren Migrationen ehrlich per E-Mail statt einen ungetesteten Ein-Klick-Umzug zu versprechen.",
      ja: "カタログ、顧客、注文はAPIと管理画面のインポーターで取り込めます。リダイレクトとSEOマッピングはストアごとの計画が必要です。未検証のワンクリック移行を約束せず、メールで正直に範囲を決めます。",
      zh: "目录、客户与订单可通过 API 和管理端导入工具迁入；重定向与 SEO 映射需逐店规划。我们通过邮件诚实界定迁移范围，而非承诺未经您数据验证的一键搬家。",
    },
    links: ["contact"],
  },
  {
    id: "languages",
    keywords: ["language", "locale", "multilingual", "currency", "ngon ngu", "tien te", "sprache", "wahrung", "言語", "通貨", "语言", "货币", "多语言"],
    answers: {
      en: "This site ships in English, Vietnamese, German, Japanese and Simplified Chinese. The product itself is multi-store, multi-channel and multi-currency, with locale-scoped catalogs and CMS pages.",
      vi: "Trang này có tiếng Anh, tiếng Việt, tiếng Đức, tiếng Nhật và tiếng Trung giản thể. Sản phẩm là đa cửa hàng, đa kênh, đa tiền tệ, với catalog và trang CMS theo locale.",
      de: "Diese Seite erscheint auf Englisch, Vietnamesisch, Deutsch, Japanisch und vereinfachtem Chinesisch. Das Produkt selbst ist Multi-Store, Multi-Channel und Multi-Währung, mit locale-bezogenen Katalogen und CMS-Seiten.",
      ja: "このサイトは英語、ベトナム語、ドイツ語、日本語、簡体字中国語で公開しています。製品自体はマルチストア、マルチチャネル、マルチ通貨で、ロケール別のカタログとCMSページを持ちます。",
      zh: "本站提供英文、越南文、德文、日文与简体中文。产品本身支持多店、多渠道、多货币，目录与 CMS 页面按语言区域划分。",
    },
  },
  {
    id: "saas",
    keywords: ["saas", "cloud", "hosted", "hosting", "may chu", "クラウド", "云服务", "托管"],
    answers: {
      en: "No, it is not SaaS. SiroCommerce is self-hosted software: your team owns the deployment, the database and the upgrades. Paid add-ons and the future Pro edition add licensing and support on the same codebase.",
      vi: "Không, đây không phải SaaS. SiroCommerce là phần mềm tự host: đội của bạn sở hữu triển khai, cơ sở dữ liệu và nâng cấp. Add-on trả phí và bản Pro tương lai thêm license và hỗ trợ trên cùng codebase.",
      de: "Nein, kein SaaS. SiroCommerce ist selbst gehostete Software: Ihr Team besitzt Deployment, Datenbank und Updates. Bezahlte Add-ons und die künftige Pro-Edition ergänzen Lizenz und Support auf derselben Codebasis.",
      ja: "いいえ、SaaSではありません。SiroCommerceはセルフホスト型ソフトウェアで、デプロイ、データベース、アップグレードは自社チームのものです。有料アドオンと将来のPro版は、同じコードベースにライセンスとサポートを加えます。",
      zh: "不是 SaaS。SiroCommerce 是自托管软件：部署、数据库与升级都归您的团队。付费插件与未来的 Pro 版在同一代码基础上增加许可与支持。",
    },
  },
  {
    id: "contact",
    keywords: ["contact", "email", "talk", "call", "support", "lien he", "ho tro", "kontakt", "連絡", "問い合わせ", "联系", "支持"],
    answers: {
      en: "Use the contact form at the bottom of this page — it composes an email in your own mail app — or write to the address shown there. Send your business model, catalog size and providers; we reply by email with the next technical questions.",
      vi: "Dùng form liên hệ ở cuối trang — form soạn email trong ứng dụng thư của bạn — hoặc viết tới địa chỉ hiển thị ở đó. Gửi mô hình kinh doanh, quy mô catalog và nhà cung cấp; chúng tôi trả lời qua email với các câu hỏi kỹ thuật tiếp theo.",
      de: "Nutzen Sie das Kontaktformular am Seitenende — es verfasst eine E-Mail in Ihrem eigenen Mailprogramm — oder schreiben Sie an die dort gezeigte Adresse. Senden Sie Geschäftsmodell, Kataloggröße und Anbieter; wir antworten per E-Mail mit den nächsten technischen Fragen.",
      ja: "ページ下部のお問い合わせフォームをご利用ください。お使いのメールアプリでメールを作成します。表示されているアドレスへ直接書くこともできます。ビジネスモデル、カタログ規模、事業者を送っていただければ、次の技術的な質問をメールで返します。",
      zh: "使用页面底部的联系表单——它会在您的邮件应用中撰写邮件——或直接写信至那里显示的地址。请发送商业模式、目录规模与服务商，我们会通过邮件回复下一步的技术问题。",
    },
    links: ["contact"],
  },
  {
    id: "license",
    keywords: ["license", "licence", "mit", "open source", "open-source", "ma nguon mo", "giay phep", "lizenz", "ライセンス", "许可", "开源"],
    answers: {
      en: "Community is MIT-licensed open source. You can self-host, modify and run it commercially; paid add-ons carry their own licences, and the packaged Pro edition is not on sale yet.",
      vi: "Bản Community là mã nguồn mở giấy phép MIT. Bạn có thể tự host, sửa đổi và vận hành thương mại; add-on trả phí có giấy phép riêng, bản Pro đóng gói chưa bán.",
      de: "Community ist MIT-lizenzierte Open Source. Selbst hosten, ändern und kommerziell betreiben ist erlaubt; bezahlte Add-ons haben eigene Lizenzen, die paketierte Pro-Edition ist noch nicht im Verkauf.",
      ja: "CommunityはMITライセンスのオープンソースです。セルフホスト、改変、商用運用が可能です。有料アドオンには個別ライセンスがあり、パッケージ版Proはまだ販売していません。",
      zh: "Community 是 MIT 许可的开源软件。可自托管、修改并商用；付费插件有各自许可，打包的 Pro 版尚未出售。",
    },
    links: ["github"],
  },
];

export function normalizeText(value: string): string {
  return value
    .toLowerCase()
    .normalize("NFD")
    .replace(/[̀-ͯ]/g, "")
    .replace(/đ/g, "d");
}

export function answerQuestion(question: string, locale: Locale): { text: string; links: Array<"demo" | "contact" | "github"> } {
  const q = ` ${normalizeText(question)} `;
  let best: Intent | null = null;
  let bestScore = 0;
  for (const intent of intents) {
    let score = 0;
    for (const keyword of intent.keywords) {
      if (q.includes(normalizeText(keyword))) score += keyword.length;
    }
    if (score > bestScore) {
      bestScore = score;
      best = intent;
    }
  }
  if (!best) {
    return { text: assistantStrings[locale].fallback, links: ["demo", "contact"] };
  }
  return { text: best.answers[locale], links: best.links ?? [] };
}
