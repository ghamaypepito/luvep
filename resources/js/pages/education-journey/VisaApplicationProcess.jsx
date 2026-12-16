import React from "react";
import Navbar from "@/components/layout/Navbar";
import Footer from "@/components/layout/Footer";
import VisaApplicationFlow from "@/components/education/VisaApplicationFlow";

export default function PublicVisaApplicationProcess() {
    return (
        <div className="min-h-screen bg-white font-urbanist">
            <Navbar />
            <div className="pt-24">
                <VisaApplicationFlow />
            </div>
            <Footer />
        </div>
    );
}
