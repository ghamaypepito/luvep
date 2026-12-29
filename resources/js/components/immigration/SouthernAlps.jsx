import React from "react";

// Thin rows of trees follow each shoreline. Fixed seed keeps the scene still on re-render.
function Pines({ start, end, base, height, color }) {
    const trees = [];
    for (let x = start; x < end; x += Math.max(2, height / 7)) {
        const scale = (height * (0.25 + 0.75 * Math.abs(Math.sin(x * 7.23)))) / 100;
        trees.push(<use key={x} href="#pine" transform={`translate(${x} ${base(x)}) scale(${scale})`} />);
    }
    return <g fill={color}>{trees}</g>;
}

export default React.memo(function SouthernAlps() {
    return (
        <svg className="alps" aria-hidden="true" viewBox="0 0 840 240" preserveAspectRatio="none">
            <defs>
                <linearGradient id="sky" x2="0" y2="1">
                    <stop stopColor="#bfe3e7" />
                    <stop offset=".7" stopColor="#fff7da" />
                </linearGradient>
                <linearGradient id="lake" x2=".2" y2="1">
                    <stop stopColor="#b1e4d8" />
                    <stop offset="1" stopColor="#47a4a4" />
                </linearGradient>
                <linearGradient id="fog">
                    <stop stopColor="#e4f3ee" />
                    <stop offset=".19" stopColor="#e4f3ee" stopOpacity=".98" />
                    <stop offset=".5" stopColor="#e4f3ee" stopOpacity="0" />
                </linearGradient>
                <linearGradient id="rock" x2=".25" y2="1">
                    <stop stopColor="#3a7087" />
                    <stop offset="1" stopColor="#82b0b4" />
                </linearGradient>
                <path
                    id="pine"
                    d="M0 0v-10L-20 -8 -9 -20 -18 -18 -7 -32 -15 -29 -6 -42 -12 -39 -5 -54 -10 -51 -4 -64 -8 -62 -3 -74 -6 -72 0 -100 5 -74 3 -75 8 -61 4 -64 10 -50 5 -53 13 -37 6 -42 16 -27 9 -30 18 -17 9 -20 21 -7 2 -10 2 0Z"
                />
                <filter id="paper">
                    <feTurbulence baseFrequency=".64" numOctaves="3" stitchTiles="stitch" />
                </filter>
            </defs>
            <path fill="url(#sky)" d="M0 0H840V240H0Z" />
            <circle cx="503" cy="110" r="57" fill="#fff5c9" />
            <g fill="#fff" opacity=".62">
                <path d="M268 73q13 -7 32 -5 15 -12 34 -7 31 -29 55 -3 21 -3 31 8 30 -2 57 7Z" />
                <path d="M684 48q13 -7 28 -6 13 -12 32 -8 31 -28 55 -6 18 -2 27 10l14 -1v11Z" />
                <path d="M374 95q30 -4 48 -3 17 -8 36 -4 19 -2 38 6Z" />
            </g>
            <path
                fill="#adc8c5"
                d="M50 147L196 92 277 134 321 111 357 128 379 120 415 133 452 115 469 118 487 103 496 108 529 86 560 119 684 144 840 87V191H0Z"
            />
            <path
                fill="#88b6bd"
                d="M259 159L366 134 406 145 440 133 467 115 493 127 534 96 569 113 616 88 657 125 699 117 725 94 733 96 755 82 773 94 822 51 840 63V187H259Z"
            />
            <path
                fill="#f7fcf6"
                d="M460 119l7 -4 26 12 41 -31 35 17 -29 -9 -3 8 -7 -8 -28 26 -6 -2 -10 6Z M732 98l23 -16 18 12 49 -43 18 12v13l-19 -17 -12 22 -1 -9 -24 21 -5 12 -23 -16Z"
            />
            <path
                fill="url(#rock)"
                d="M377 173L433 149 448 150 483 139 502 123 515 127 537 107 546 111 561 86 574 92 589 78 599 81 610 59 617 62 635 31 641 40 650 43 672 72 680 70 692 91 702 84 714 97 726 91 755 122 788 123 840 97V183Z"
            />
            <path
                fill="#d7ebe7"
                d="M445 151L483 139 502 123 515 127 537 107 546 111 561 86 574 92 589 78 599 81 610 59 617 62 635 31 641 40 650 43 672 72 680 70 692 91 702 84 714 97 726 91 755 122 727 105 718 116 700 95 694 104 679 88 655 76 651 61 638 53 631 73 622 74 617 90 606 96 584 122 572 113 532 139 545 119 520 139 501 132 491 145Z"
            />
            <g fill="#fffef1">
                <path d="M518 125L537 107 546 111 561 86 574 92 589 78 599 81 610 59 617 62 635 31 629 55 622 66 624 72 612 70 605 87 594 92 595 85 581 103 584 89 559 112 562 93 545 118 537 111Z" />
                <path d="M635 31L641 40 650 43 672 72 680 70 692 91 678 78 672 82 654 64 659 75 644 48 641 51Z M692 91l10 -7 12 13 12 -6 19 23 -20 -17 -13 5 -10 -12Z" />
                <path d="M632 76l-7 18 -12 4 -16 23 -20 15 16 -18 13 -21 12 -6Z M647 83l9 18 21 16 -13 -17Z M577 113l-22 22 -23 9 18 -10Z" />
            </g>
            <path
                fill="#35687c"
                opacity=".8"
                d="M636 49l-2 24 7 12 -4 22 14 16 -7 -24 4 -15Z M668 82l13 25 20 15 -12 -16Z M618 107l-37 42 28 -21Z M719 117l33 33 -37 -21Z"
            />
            <path
                fill="#588e95"
                d="M319 185l121 -19 71 -15 32 1 53 -19 17 -1 38 -20 48 20 21 -2 38 -23 22 1 60 -33v113Z"
            />
            <path fill="#3e8186" d="M428 187L553 165 610 160 636 151 655 151 713 128 766 130 840 90V189Z" />
            <path fill="#367579" d="M0 134L235 117 285 127 345 135 379 150 409 151 489 176 552 183H0Z" />
            <path fill="url(#lake)" d="M0 181H840V240H0Z" />
            <path
                fill="#fff9e0"
                opacity=".75"
                d="M384 181H649L495 184 553 186 412 190 491 185Z M347 198L490 193 455 197 521 198Z M527 206l93 -2 -65 3Z M360 223l160 -5 -59 4Z"
            />
            <path fill="#397b77" d="M540 181Q583 172 627 169T731 141L840 116V183Z" />
            <Pines start={619} end={842} base={(x) => 173 - (x - 619) * 0.23} height={16} color="#397b77" />
            <path fill="#205e59" d="M611 190L660 181 728 173 774 155 840 139V196Z" />
            <Pines start={655} end={840} base={(x) => 189 - (x - 655) ** 2 * 0.0013} height={26} color="#205e59" />
            <path fill="#93c8b4" d="M607 190L771 193 706 196 777 199 732 202Z" />
            <path fill="#2c7372" d="M0 136L279 144 336 167 356 181 434 199 314 203 0 212Z" />
            <Pines start={255} end={392} base={(x) => 149 + (x - 255) * 0.36} height={24} color="#2c7372" />
            <path fill="#165e58" d="M0 173L296 175 362 204 411 215 454 220 314 225 0 222Z" />
            <Pines start={253} end={399} base={(x) => 163 + (x - 253) * 0.41} height={36} color="#165e58" />
            <g fill="#fffceb">
                <path d="M566 191v22h-13Z M568 197v16h8Z" />
                <path d="M548 215h31l-5 3h-21Z" fill="#194c48" />
                <path d="M536 219h37l-24 1Z" />
            </g>
            <path fill="#154e4a" d="M618 241L652 224 701 218 738 193 839 159 840 241Z" />
            <Pines start={667} end={840} base={(x) => 230 - (x - 667) * 0.38} height={48} color="#154e4a" />
            <g fill="#0b413e">
                <use href="#pine" transform="translate(747 234) scale(.94)" />
                <use href="#pine" transform="translate(787 225) scale(1.26)" />
                <use href="#pine" transform="translate(816 210) scale(1.52)" />
                <use href="#pine" transform="translate(840 190) scale(1.08)" />
                <path d="M617 240Q712 221 741 208T840 179V240Z" />
            </g>
            <path fill="url(#fog)" d="M0 0H840V240H0Z" />
            <path
                d="M292 118C386 121 355 19 466 43S517 107 573 32"
                stroke="#26645e"
                strokeDasharray="4 5"
                strokeLinecap="round"
                strokeWidth="1.4"
                fill="none"
                opacity=".78"
            />
            <path
                d="M0 -17Q4 -17 3 -5L20 5V9L3 5 2 14 8 18V20L0 18 -8 20V18L-2 14 -3 5 -20 9V5L-3 -5Q-4 -17 0 -17Z"
                fill="#19574e"
                transform="translate(579 25) rotate(42) scale(.81)"
            />
            <path filter="url(#paper)" opacity=".075" d="M0 0H840V240H0Z" />
        </svg>
    );
});
