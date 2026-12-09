import React, { useRef, useState } from 'react';
import { motion } from 'framer-motion';
import { Search, ArrowLeft } from 'react-feather';
import Navbar from "@/components/layout/Navbar";
import Footer from "@/components/layout/Footer";
import ScrollToTop from "@/components/ui/ScrollToTop";
import PromoBanner from "@/components/ui/PromoBanner";
import PromoModal from "@/components/ui/PromoModal";
import { INDUSTRY_CATEGORIES } from "@/data/industryCategories";
import DiscoverCarousel from "@/components/programs/DiscoverCarousel";

// Assets
import heroBg from "@assets/Services/education.png";
import ProgramCard from "@/components/programs/ProgramCard";


export default function ProgramsLevels({ programs = [], activePromos = [] }) {
    const [searchQuery, setSearchQuery] = useState('');
    // activeFilter values:
    //   'all' | 'diplomas' | 'bachelors' | 'masters' — existing level filters
    //   `industry:${id}` — filter by industry programme list (Industry tab)
    const [activeFilter, setActiveFilter] = useState('all');
    const [visibleCount, setVisibleCount] = useState(8); // Start with 8 visible cards
    const [industryOpen, setIndustryOpen] = useState(false); // hover dropdown
    const gridRef = useRef(null);

    // Match a program to an industry by checking if its title contains any of
    // the industry's curated programme names (or vice versa). Substring +
    // case-insensitive so "Bachelor of Nursing (Adult)" still hits "Bachelor
    // of Nursing" from the industry list.
    const programMatchesIndustry = (program, industry) => {
        const t = (program.title || '').toLowerCase();
        if (! t) return false;
        return industry.programs.some((p) => {
            const q = p.toLowerCase();
            return t.includes(q) || q.includes(t);
        });
    };

    const filteredPrograms = programs
        .filter(program => {
            const matchesSearch = (program.title || '').toLowerCase().includes(searchQuery.toLowerCase()) ||
                (program.institution || '').toLowerCase().includes(searchQuery.toLowerCase()) ||
                (program.school_name || '').toLowerCase().includes(searchQuery.toLowerCase());
            let matchesFilter = true;
            if (activeFilter.startsWith('industry:')) {
                const id = Number(activeFilter.split(':')[1]);
                const ind = INDUSTRY_CATEGORIES.find((i) => i.id === id);
                matchesFilter = ind ? programMatchesIndustry(program, ind) : true;
            } else if (activeFilter !== 'all') {
                matchesFilter = program.category === activeFilter;
            }
            return matchesSearch && matchesFilter;
        })
        .sort((a, b) => (Number(b.level) || 0) - (Number(a.level) || 0)); // highest level (9) first

    // Human-readable label for the Industry tab when an industry is active,
    // so the user sees which industry is filtering rather than the raw slug.
    const activeIndustry = activeFilter.startsWith('industry:')
        ? INDUSTRY_CATEGORIES.find((i) => i.id === Number(activeFilter.split(':')[1]))
        : null;

    const pickIndustry = (id) => {
        setActiveFilter(`industry:${id}`);
        setIndustryOpen(false);
        setVisibleCount(12);
        requestAnimationFrame(() => {
            gridRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    };

    const visiblePrograms = filteredPrograms.slice(0, visibleCount);

    // Category groups for the stacked carousels shown in the "All Programs"
    // view — each respects the active search. Ordered Diplomas → Bachelor →
    // PG/Masters to match the marketing layout.
    const CATEGORY_ROWS = [
        { key: 'diplomas', title: 'Diplomas' },
        { key: 'bachelors', title: 'Bachelor' },
        { key: 'masters', title: 'PG / Masters' },
    ];
    const byCat = (key) => filteredPrograms.filter((p) => p.category === key);

    // Search control — rendered on the right of the first category title.
    const searchBar = (
        <div className="relative w-full md:w-[300px] lg:w-[380px]">
            <input
                type="text"
                placeholder="Search programs..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="w-full pl-6 pr-12 py-3 rounded-full border border-gray-200 bg-white text-gray-600 placeholder-gray-400/80 focus:outline-none focus:border-gray-400 focus:ring-0 transition-colors text-base font-light tracking-wide shadow-sm"
            />
            <button className="absolute right-4 top-1/2 -translate-y-1/2 p-1.5 group" aria-label="Search">
                <Search className="w-5 h-5 text-black group-hover:scale-110 transition-transform duration-200" strokeWidth={2} />
            </button>
        </div>
    );

    const handleSeeMore = () => {
        setVisibleCount(prev => prev + 12); // Show 12 more on click
    };

    return (
        <div className="min-h-screen bg-white font-urbanist overflow-x-hidden">
            <Navbar />

            {/* Live programme promotions — strip below navbar (hidden when none) */}
            <PromoBanner promos={activePromos} variant="strip" />
            <PromoModal promos={activePromos} />

            {/* Featured promo card — only renders if there are active promos */}
            {activePromos.length > 0 && <PromoBanner promos={activePromos} variant="card" />}

            {/* Hero Section with Overlaid Statistics */}
            <section className="relative h-[70vh] min-h-[500px] flex items-center justify-center overflow-visible mb-20">
                <img
                    src={heroBg}
                    alt="University Building"
                    className="absolute inset-0 w-full h-full object-cover"
                />
                <div className="absolute inset-0 bg-black/30"></div>

                <div className="relative z-10 container mx-auto px-4 text-center">
                    <motion.h1
                        initial={{ opacity: 0, y: 30 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.8 }}
                        className="text-3xl md:text-4xl lg:text-5xl font-normal text-white max-w-3xl mx-auto leading-tight tracking-wide"
                        style={{ fontWeight: 400 }}
                    >
                        good education to build a <span className="font-bold">better future</span>
                    </motion.h1>
                </div>

                {/* Statistics Bar - Overlaid at bottom */}
                <div className="absolute bottom-0 left-0 right-0 translate-y-1/2 z-20">
                    <div className="container mx-auto px-4">
                        <div className="bg-[#1a1a1a] py-6 md:py-8 rounded-2xl shadow-[0_20px_40px_-15px_rgba(0,0,0,0.5)] max-w-6xl mx-auto border border-white/5 backdrop-blur-sm">
                            <div className="grid grid-cols-2 md:grid-cols-4 gap-8 md:gap-12 text-center text-white relative">
                                {/* Dividers for larger screens */}
                                <div className="hidden md:block absolute top-1/2 left-1/4 -translate-y-1/2 w-px h-12 bg-white/10"></div>
                                <div className="hidden md:block absolute top-1/2 left-1/2 -translate-y-1/2 w-px h-12 bg-white/10"></div>
                                <div className="hidden md:block absolute top-1/2 left-3/4 -translate-y-1/2 w-px h-12 bg-white/10"></div>

                                <motion.div
                                    initial={{ opacity: 0, y: 20 }}
                                    whileInView={{ opacity: 1, y: 0 }}
                                    viewport={{ once: true }}
                                    transition={{ delay: 0.1 }}
                                    className="flex flex-col items-center justify-center p-2"
                                >
                                    <h3 className="text-4xl md:text-6xl font-bold mb-3 tracking-tight">12+</h3>
                                    <p className="text-[10px] md:text-xs text-gray-500 uppercase tracking-[0.2em] font-medium">Categories<br />Programs</p>
                                </motion.div>
                                <motion.div
                                    initial={{ opacity: 0, y: 20 }}
                                    whileInView={{ opacity: 1, y: 0 }}
                                    viewport={{ once: true }}
                                    transition={{ delay: 0.2 }}
                                    className="flex flex-col items-center justify-center p-2"
                                >
                                    <h3 className="text-4xl md:text-6xl font-bold mb-3 tracking-tight">5-9</h3>
                                    <p className="text-[10px] md:text-xs text-gray-400 uppercase tracking-[0.2em] font-medium">Levels Offered</p>
                                </motion.div>
                                <motion.div
                                    initial={{ opacity: 0, y: 20 }}
                                    whileInView={{ opacity: 1, y: 0 }}
                                    viewport={{ once: true }}
                                    transition={{ delay: 0.3 }}
                                    className="flex flex-col items-center justify-center p-2"
                                >
                                    <h3 className="text-4xl md:text-6xl font-bold mb-3 tracking-tight">63</h3>
                                    <p className="text-[10px] md:text-xs text-gray-500 uppercase tracking-[0.2em] font-medium">Fields of Study</p>
                                </motion.div>
                                <motion.div
                                    initial={{ opacity: 0, y: 20 }}
                                    whileInView={{ opacity: 1, y: 0 }}
                                    viewport={{ once: true }}
                                    transition={{ delay: 0.4 }}
                                    className="flex flex-col items-center justify-center p-2"
                                >
                                    <h3 className="text-4xl md:text-6xl font-bold mb-3 tracking-tight">25+</h3>
                                    <p className="text-[10px] md:text-xs text-gray-500 uppercase tracking-[0.2em] font-medium">Partners<br />Institutions</p>
                                </motion.div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {/* Search Section */}
            <section ref={gridRef} className="py-20 bg-white scroll-mt-24">
                <div className="container mx-auto px-4 max-w-7xl">
                    <div className="mt-16" />


                    {/* Back to all — shown when a category "See More" opened its grid */}
                    {activeFilter !== 'all' && (
                        <div className="mb-10">
                            <button
                                onClick={() => { setActiveFilter('all'); setVisibleCount(8); }}
                                className="inline-flex items-center gap-2 text-xs font-bold text-gray-500 hover:text-[#282728] uppercase tracking-widest transition-colors"
                            >
                                <ArrowLeft size={14} strokeWidth={2} />
                                All Programmes
                            </button>
                        </div>
                    )}

                    {/* All Programs → stacked category carousels (Diplomas,
                        Bachelor, PG/Masters). A specific tab / industry filter
                        falls through to the classic grid below. */}
                    {activeFilter === 'all' && (
                        <div>
                            {CATEGORY_ROWS.map((row, idx) => (
                                <DiscoverCarousel
                                    key={row.key}
                                    title={row.title}
                                    programs={byCat(row.key)}
                                    onSeeMore={() => setActiveFilter(row.key)}
                                    headerRight={idx === 0 ? searchBar : undefined}
                                />
                            ))}
                        </div>
                    )}

                    {/* Program Cards Grid — filtered views only */}
                    {activeFilter !== 'all' && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-8">
                        {visiblePrograms.map((program, index) => (
                            <motion.div
                                key={program.id}
                                initial={{ opacity: 0, y: 20 }}
                                whileInView={{ opacity: 1, y: 0 }}
                                viewport={{ once: true }}
                                transition={{ delay: index * 0.05 }}
                            >
                                <ProgramCard program={program} />
                            </motion.div>
                        ))}
                    </div>
                    )}

                    {/* See More Button — grid (filtered) views only */}
                    {activeFilter !== 'all' && visibleCount < filteredPrograms.length && (
                        <div className="text-center mt-16">
                            <button
                                onClick={handleSeeMore}
                                className="text-sm font-bold text-gray-500 hover:text-gray-900 transition-colors uppercase tracking-widest"
                            >
                                See More
                            </button>
                        </div>
                    )}

                    {/* No Results */}
                    {filteredPrograms.length === 0 && (
                        <div className="text-center py-12">
                            <p className="text-gray-600 text-sm">No programs found matching your criteria.</p>
                        </div>
                    )}
                </div>
            </section>

            <ScrollToTop />
            <Footer />
        </div>
    );
}
