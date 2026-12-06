import React from "react";
import {
  AbsoluteFill,
  Img,
  Sequence,
  interpolate,
  spring,
  staticFile,
  useCurrentFrame,
  useVideoConfig,
} from "remotion";

const INK = "#1c221d";
const PAPER = "#f6f2e9";
const RUST = "#8b3d28";
const OLIVE = "#415a42";
const SERIF = "Georgia, 'Times New Roman', serif";
const SANS = "Helvetica, Arial, sans-serif";

function useFadeIn(delay = 0, dur = 18) {
  const frame = useCurrentFrame();
  return interpolate(frame, [delay, delay + dur], [0, 1], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });
}

function Shot({ src, caption, callout, x, y }: { src: string; caption: string; callout: string; x: number; y: number }) {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const scale = interpolate(frame, [0, 150], [1.04, 1.0]);
  const enter = spring({ frame, fps, config: { damping: 200 } });
  const calloutIn = spring({ frame: frame - 34, fps, config: { damping: 16, stiffness: 120 } });
  return (
    <AbsoluteFill style={{ background: PAPER, padding: 56 }}>
      <div style={{ opacity: enter, transform: `translateY(${(1 - enter) * 36}px)` }}>
        <div style={{ fontFamily: SANS, fontSize: 21, letterSpacing: 4, color: RUST, fontWeight: 700, textTransform: "uppercase" }}>
          SiroCommerce · live demo
        </div>
        <div style={{ fontFamily: SERIF, fontSize: 54, color: INK, margin: "10px 0 26px", lineHeight: 1.08 }}>{caption}</div>
      </div>
      <div
        style={{
          position: "relative",
          flex: 1,
          border: "2px solid #c9bfad",
          borderRadius: 10,
          overflow: "hidden",
          boxShadow: "0 30px 70px rgba(28,34,29,0.18)",
          opacity: enter,
        }}
      >
        <div style={{ position: "absolute", top: 0, left: 0, right: 0, height: 40, background: "#faf6ee", borderBottom: "1px solid #ddd5c6", display: "flex", alignItems: "center", gap: 8, paddingLeft: 16, zIndex: 2 }}>
          {[0, 1, 2].map((i) => (
            <span key={i} style={{ width: 11, height: 11, borderRadius: "50%", background: i === 0 ? "#b98b74" : "#c9bfad", display: "inline-block" }} />
          ))}
          <span style={{ marginLeft: 14, fontFamily: "monospace", fontSize: 16, color: "#5a6157", background: PAPER, border: "1px solid #ddd5c6", borderRadius: 4, padding: "3px 14px" }}>
            ecommerce.sirophp.com
          </span>
        </div>
        <Img
          src={staticFile(src)}
          style={{ width: "100%", height: "100%", objectFit: "cover", objectPosition: "top", transform: `scale(${scale})`, paddingTop: 40, boxSizing: "border-box" }}
        />
        <div
          style={{
            position: "absolute",
            left: `${x}%`,
            top: `${y}%`,
            transform: `translate(-50%,-50%) scale(${calloutIn})`,
            opacity: calloutIn,
            background: INK,
            color: PAPER,
            fontFamily: SANS,
            fontSize: 22,
            fontWeight: 700,
            padding: "12px 22px",
            borderRadius: 4,
            boxShadow: "0 14px 34px rgba(28,34,29,0.35)",
            whiteSpace: "nowrap",
          }}
        >
          {callout}
        </div>
      </div>
    </AbsoluteFill>
  );
}

function Numbers() {
  const stats: Array<[string, string]> = [
    ["31", "first-party plugins"],
    ["28", "published today"],
    ["18", "industry presets"],
    ["655", "OpenAPI operations"],
  ];
  return (
    <AbsoluteFill style={{ background: INK, padding: 72, justifyContent: "center" }}>
      <div style={{ fontFamily: SANS, fontSize: 21, letterSpacing: 4, color: "#b98b74", fontWeight: 700, textTransform: "uppercase" }}>
        Capability proof
      </div>
      <div style={{ fontFamily: SERIF, fontSize: 58, color: PAPER, margin: "12px 0 52px", lineHeight: 1.1 }}>
        Numbers you can check,
        <br />
        not logos you can&rsquo;t.
      </div>
      <div style={{ display: "flex", gap: 44 }}>
        {stats.map(([value, label], i) => (
          <Stat key={label} value={value} label={label} delay={i * 14} />
        ))}
      </div>
    </AbsoluteFill>
  );
}

function Stat({ value, label, delay }: { value: string; label: string; delay: number }) {
  const opacity = useFadeIn(delay);
  const frame = useCurrentFrame();
  const y = interpolate(frame, [delay, delay + 20], [26, 0], { extrapolateLeft: "clamp", extrapolateRight: "clamp" });
  return (
    <div style={{ opacity, transform: `translateY(${y}px)`, borderTop: "2px solid #415a42", paddingTop: 18, minWidth: 210 }}>
      <div style={{ fontFamily: SERIF, fontSize: 76, color: PAPER, lineHeight: 1 }}>{value}</div>
      <div style={{ fontFamily: SANS, fontSize: 21, color: "#c9bfad", marginTop: 10 }}>{label}</div>
    </div>
  );
}

function Outro() {
  const opacity = useFadeIn(0, 24);
  return (
    <AbsoluteFill style={{ background: PAPER, padding: 72, justifyContent: "center", opacity }}>
      <div style={{ fontFamily: SERIF, fontSize: 44, color: INK }}>
        siro<span style={{ color: RUST }}>/</span>commerce
      </div>
      <div style={{ fontFamily: SERIF, fontSize: 66, color: INK, lineHeight: 1.12, margin: "26px 0 30px", maxWidth: 980 }}>
        Community is free under MIT.
        <br />
        Run it on your infrastructure.
      </div>
      <div style={{ display: "flex", gap: 18, fontFamily: SANS, fontSize: 24, fontWeight: 700 }}>
        <span style={{ background: RUST, color: "#fffdf8", padding: "16px 30px", borderRadius: 4 }}>ecommerce.sirophp.com</span>
        <span style={{ border: `2px solid ${OLIVE}`, color: OLIVE, padding: "14px 30px", borderRadius: 4 }}>Community on GitHub</span>
      </div>
    </AbsoluteFill>
  );
}

export const Intro: React.FC = () => {
  return (
    <AbsoluteFill style={{ background: PAPER }}>
      <Sequence durationInFrames={150}>
        <Shot src="storefront-home.webp" caption="One core for D2C, B2B and marketplace." callout="Live production storefront" x={72} y={30} />
      </Sequence>
      <Sequence from={150} durationInFrames={135}>
        <Shot src="storefront-category.webp" caption="Catalog, filters and pricing — built in." callout="22 filter options, no plugin stack" x={30} y={72} />
      </Sequence>
      <Sequence from={285} durationInFrames={135}>
        <Shot src="storefront-pdp.webp" caption="Checkout with your own payment rails." callout="COD · VNPay · MoMo · Stripe" x={72} y={76} />
      </Sequence>
      <Sequence from={420} durationInFrames={135}>
        <Numbers />
      </Sequence>
      <Sequence from={555} durationInFrames={105}>
        <Outro />
      </Sequence>
    </AbsoluteFill>
  );
};
