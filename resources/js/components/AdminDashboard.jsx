import { useState } from "react";
import { ArrowUpRight, ArrowDownRight } from "lucide-react";
import "../../css/admin-dashboard.css";
export const format = (value) => Number(value ?? 0).toLocaleString("en-US");
export const date = (d, opts = { weekday: "short", day: "numeric", month: "short", year: "numeric" }) =>
    d.toLocaleDateString("en-GB", opts);
export function Metrics({ items, trends = false }) {
    return (
        <section className="metrics" aria-label="Key figures">
            {items.map(([name, value, Icon, delta, note], i) => (
                <div key={name} className="metric">
                    {!i && (
                        <svg
                            className="thread"
                            viewBox="0 0 300 160"
                            preserveAspectRatio="none"
                            aria-hidden="true"
                        >
                            {Array.from({ length: 32 }, (_, j) => (
                                <path
                                    key={j}
                                    d={`M${35 + j * 5} 179 C180 ${191 - j * 2.1} 198 ${20 + j * 4} 320 ${30 + j * 3.9}`}
                                    strokeWidth=".85"
                                    fill="none"
                                    stroke="currentColor"
                                />
                            ))}
                        </svg>
                    )}
                    <div className="metricName">
                        <Icon size={17} />
                        {name}
                    </div>
                    <strong>{value}</strong>
                    <div className="note">
                        {delta !== null && (
                            <b className={i === 2 && delta !== "0" ? "down" : ""}>
                                {trends &&
                                    (i === 2 ? <ArrowDownRight size={13} /> : <ArrowUpRight size={13} />)}
                                {delta}
                            </b>
                        )}
                        {note || "from last month"}
                    </div>
                </div>
            ))}
        </section>
    );
}
export function Title({ children, side }) {
    return (
        <div className="panelTitle">
            <h2>{children}</h2>
            {side}
        </div>
    );
}
export function BarChart({ data, standard = false }) {
    const [hover, setHover] = useState(null);
    const max = standard
        ? 10000
        : 4 * Math.ceil(Math.max(1, ...data.flatMap(([, open, done]) => [open, done])) / 4);
    return (
        <div className={"plot" + (standard ? " single" : "")}>
            {[4, 3, 2, 1, 0].map((i) => (
                <div key={i} className="gridline" style={{ top: (4 - i) * 25 + "%" }}>
                    <span>{standard && i ? i * 2.5 + "k" : (i * max) / 4}</span>
                </div>
            ))}
            {data.map(([name, open, done, due], i) => (
                <div
                    key={name}
                    role="img"
                    tabIndex={0}
                    className={"column " + (hover === i ? "over" : "")}
                    onPointerEnter={() => setHover(i)}
                    onPointerLeave={() => setHover(null)}
                    onFocus={() => setHover(i)}
                    onBlur={() => setHover(null)}
                    onKeyDown={(e) => e.key === "Escape" && setHover(null)}
                    aria-label={
                        standard
                            ? name + " " + format(open) + " leads"
                            : name +
                              " " +
                              open +
                              " open, " +
                              due +
                              " overdue, " +
                              done +
                              " completed in seven days"
                    }
                >
                    {[open, done].slice(0, standard ? 1 : 2).map((v, k) => (
                        <span
                            key={k}
                            className={"bar " + (k ? "pale" : "")}
                            style={{ height: (v / max) * 100 + "%", animationDelay: 40 * i + "ms" }}
                        ></span>
                    ))}
                    <span className="barname">{name === "Accommodation" ? "Accom." : name}</span>
                    {hover === i && (
                        <span aria-hidden className={"tip " + (i < 2 ? "left" : i > 3 ? "right" : "")}>
                            <b>{name}</b>
                            {standard ? (
                                format(open) + " leads"
                            ) : (
                                <>
                                    {open} open · {due} overdue
                                    <br />
                                    {done} done in 7 days
                                </>
                            )}
                        </span>
                    )}
                </div>
            ))}
        </div>
    );
}
