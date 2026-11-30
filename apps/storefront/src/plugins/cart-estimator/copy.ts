/**
 * Cart Estimator copy (EN + VI, spec §5.2). The disclosure wording is fixed
 * by the spec, not a lane improvisation. No machine-translated third locale
 * is shipped.
 */

export type EstimatorLocale = "en" | "vi";

export interface EstimatorCopy {
  title: string;
  prompt: string;
  country: string;
  selectCountry: string;
  region: string;
  selectRegion: string;
  otherRegion: string;
  regionPlaceholder: string;
  postcode: string;
  postcodePlaceholder: string;
  postcodeOptional: string;
  estimate: string;
  estimating: string;
  retry: string;
  retryCooldown: string;
  savedAddress: string;
  methodsTitle: string;
  estimatedShipping: string;
  freeEstimated: string;
  estimatedTax: string;
  taxAtCheckout: string;
  cartSubtotal: string;
  estimatedTotal: string;
  estimatedTotalExclTax: string;
  freeOver: string;
  disclaimer: string;
  live: string;
  estimated: string;
  liveNote: string;
  fallbackReason: string;
  validationError: string;
  regionRequired: string;
  postcodeTooLong: string;
  networkError: string;
  unavailableError: string;
  methodsUnavailable: string;
  tooManyTries: string;
  etaDays: string;
  etaDay: string;
  etaRange: string;
}

export const ESTIMATOR_COPY: Record<EstimatorLocale, EstimatorCopy> = {
  en: {
    title: "Estimate shipping & tax",
    prompt: "Enter a destination to see shipping methods and an estimated total before checkout.",
    country: "Country",
    selectCountry: "Choose a country",
    region: "Region",
    selectRegion: "Choose a province/city",
    otherRegion: "Other province/city",
    regionPlaceholder: "Province, state or region",
    postcode: "Postcode",
    postcodePlaceholder: "Postcode",
    postcodeOptional: "optional",
    estimate: "Estimate",
    estimating: "Estimating…",
    retry: "Retry",
    retryCooldown: "Retry available in {seconds}s",
    savedAddress: "Using your saved address — you can change it below.",
    methodsTitle: "Shipping methods",
    estimatedShipping: "Estimated shipping ({method})",
    freeEstimated: "Free (estimated)",
    estimatedTax: "Estimated tax",
    taxAtCheckout: "Tax calculated at checkout.",
    cartSubtotal: "Cart subtotal",
    estimatedTotal: "Estimated total",
    estimatedTotalExclTax: "Estimated total (excl. tax)",
    freeOver: "Free shipping on orders from {threshold}.",
    disclaimer: "This is an estimate. The exact fee, tax and total are confirmed at checkout.",
    live: "Live price",
    estimated: "Estimate",
    liveNote: "Fee and timing are provided by the carrier.",
    fallbackReason: "Using the default rate card.",
    validationError: "Those delivery details aren't valid. Please check your entries.",
    regionRequired: "Region is required.",
    postcodeTooLong: "Postcode must be 16 characters or fewer.",
    networkError: "Couldn't reach the shipping service.",
    unavailableError: "Shipping isn't available for this area right now.",
    methodsUnavailable: "Shipping methods unavailable for this area right now.",
    tooManyTries: "Too many tries — wait a moment, then retry.",
    etaDays: "{min}–{max} days",
    etaDay: "{days} day",
    etaRange: "{min}–{max} days",
  },
  vi: {
    title: "Ước tính phí ship & thuế",
    prompt: "Nhập điểm đến để xem phương thức giao hàng và tổng tiền ước tính trước khi thanh toán.",
    country: "Quốc gia",
    selectCountry: "Chọn quốc gia",
    region: "Tỉnh/Thành phố",
    selectRegion: "Chọn tỉnh/thành",
    otherRegion: "Tỉnh/thành khác",
    regionPlaceholder: "Tỉnh, bang hoặc khu vực",
    postcode: "Mã bưu chính",
    postcodePlaceholder: "Mã bưu chính",
    postcodeOptional: "không bắt buộc",
    estimate: "Ước tính",
    estimating: "Đang ước tính…",
    retry: "Thử lại",
    retryCooldown: "Thử lại sau {seconds} giây",
    savedAddress: "Đang dùng địa chỉ đã lưu của bạn — bạn có thể sửa bên dưới.",
    methodsTitle: "Phương thức giao hàng",
    estimatedShipping: "Phí ship ước tính ({method})",
    freeEstimated: "Miễn phí (ước tính)",
    estimatedTax: "Thuế ước tính",
    taxAtCheckout: "Thuế được tính ở bước thanh toán.",
    cartSubtotal: "Tạm tính giỏ hàng",
    estimatedTotal: "Tổng ước tính",
    estimatedTotalExclTax: "Tổng ước tính (chưa gồm thuế)",
    freeOver: "Miễn phí vận chuyển cho đơn từ {threshold}.",
    disclaimer: "Đây là ước tính. Phí, thuế và tổng tiền chính xác được xác nhận ở bước thanh toán.",
    live: "Giá thật",
    estimated: "Ước tính",
    liveNote: "Phí và thời gian do đơn vị vận chuyển cung cấp.",
    fallbackReason: "Đang dùng bảng giá mặc định.",
    validationError: "Thông tin giao hàng chưa hợp lệ. Vui lòng kiểm tra lại.",
    regionRequired: "Vui lòng nhập tỉnh/thành.",
    postcodeTooLong: "Mã bưu chính tối đa 16 ký tự.",
    networkError: "Không thể kết nối dịch vụ vận chuyển.",
    unavailableError: "Tạm thời chưa có phí vận chuyển cho khu vực này.",
    methodsUnavailable: "Tạm thời chưa có phương thức giao hàng cho khu vực này.",
    tooManyTries: "Thử quá nhiều lần — chờ một lát rồi thử lại.",
    etaDays: "{min}–{max} ngày",
    etaDay: "{days} ngày",
    etaRange: "{min}–{max} ngày",
  },
};

export function estimatorCopy(locale: string | undefined): EstimatorCopy {
  return locale === "vi" ? ESTIMATOR_COPY.vi : ESTIMATOR_COPY.en;
}

/** The 8 PDP provinces (DeliveryEstimator.tsx) — the VN region select. */
export const VN_PROVINCES: readonly string[] = [
  "Hà Nội",
  "TP. Hồ Chí Minh",
  "Đà Nẵng",
  "Hải Phòng",
  "Cần Thơ",
  "Huế",
  "Đồng Nai",
  "Quảng Ninh",
];

/** Country select options (ISO 3166-1 alpha-2). VN first, then common others. */
export const ESTIMATOR_COUNTRIES: readonly { code: string; name: string }[] = [
  { code: "VN", name: "Vietnam" },
  { code: "US", name: "United States" },
  { code: "GB", name: "United Kingdom" },
  { code: "DE", name: "Germany" },
  { code: "FR", name: "France" },
  { code: "JP", name: "Japan" },
  { code: "KR", name: "South Korea" },
  { code: "SG", name: "Singapore" },
  { code: "AU", name: "Australia" },
  { code: "CA", name: "Canada" },
  { code: "TH", name: "Thailand" },
  { code: "MY", name: "Malaysia" },
  { code: "ID", name: "Indonesia" },
  { code: "PH", name: "Philippines" },
  { code: "CN", name: "China" },
  { code: "IN", name: "India" },
  { code: "NL", name: "Netherlands" },
  { code: "ES", name: "Spain" },
  { code: "IT", name: "Italy" },
  { code: "NZ", name: "New Zealand" },
];
