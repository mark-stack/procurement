import {computed} from "vue";

/**
 * The single source of truth for the landing page savings/ROI figures.
 *
 * The hero headline, the pricing comparison table and the SavingsCalculator widget all
 * showed the same numbers from three copy-pasted implementations, so a change to one
 * left the others quietly disagreeing on the same screen. Everything now derives from
 * here instead.
 *
 * @param {{annualRevenueMillions: number, yieldIncreasePct: number}} inputs reactive, driven by the sliders
 * @param {{years: number, whichPlan: string, fullPriceMultiYear: number, multiYearTermYears: ?number, fullPriceAnnual: number, fullPriceMonthly: number, fullPriceWeekly: number, firstYearDiscount: number}} plan fixed for the page
 */
export default function useSavings(inputs, plan){
    //Above this the ratio stops reading as a real number and starts reading as a sales pitch
    const maxCredibleRoi = 50;

    const weeksPerYear = 52;
    const monthsPerYear = 12;

    /*
     * What the merchant pays to weigh an offcut back in, as a share of what the steel cost.
     *
     * A constant rather than a slider. It is a figure out of the reader's own merchant agreement that
     * they will not have to hand on a landing page, and asking them for it put a control next to the
     * saving that only ever made the saving smaller. Thirteen points is the rate the application's own
     * cost model defaults to, so the calculator and the product agree on it.
     */
    const scrapRefundPct = 13;

    /*
     * What share of a fabricator's annual revenue goes on steel sections (beams, channels, angles,
     * tube - the bars the saw cuts), as opposed to plate, fittings, paint, labour and margin.
     *
     * A constant for the same reason the scrap refund is: the reader knows their turnover offhand and
     * will not know their section spend offhand. Thirty percent puts the default $5m shop at the
     * $1.5m of sections the page has always been struck on, so the headline did not move when the
     * slider changed units. The calculator states the ratio under the slider so nobody has to guess.
     */
    const steelSectionsPctOfRevenue = 30;

    //What is left after the first year discount, e.g. 10% off = 0.9
    const fractionalPrice = (100-plan.firstYearDiscount)/100;

    /*
     * Yield by hand-nesting a cut list today, as a share of what is bought. A constant, no longer a
     * slider: the reader is asked how much YIELD they expect to gain, and the "where it comes from"
     * band needs a starting point to draw that against. Ninety is a little kinder to the trade than it
     * deserves (manual nesting on sections runs nearer 88%), so the page understates rather than
     * overstates.
     */
    const handNestedYieldPct = 90;

    /**
     * Yield once the same list is nested here: today's yield plus the gain the reader has set.
     */
    const nestedYieldPct = computed(() => round1(handNestedYieldPct + inputs.yieldIncreasePct));

    /**
     * The share of annual spend that stops being waste and becomes structure - the only thing the
     * saving is struck on. It IS the yield increase: each point of yield gained is a point of what
     * is bought that no longer needs buying.
     */
    const materialRecoveredPct = computed(() => round1(inputs.yieldIncreasePct));

    /**
     * Material no longer bought, less the scrap value those offcuts would have been sold
     * for anyway. The scrap refund is a deduction because it is money the yard already
     * recovers today, so counting it as a saving would bill for it twice.
     */
    const savings = computed(() => {
        const annualSpend = inputs.annualRevenueMillions * 1000000 * (steelSectionsPctOfRevenue/100);
        const annualMaterialSaved = annualSpend * (materialRecoveredPct.value/100);
        const annualScrapRefund = annualMaterialSaved * (scrapRefundPct/100);

        return plan.years * (annualMaterialSaved - annualScrapRefund);
    });

    /**
     * What the software costs across the same period the savings are measured over, so the
     * two sides of the ratio always cover the same number of years.
     */
    const priceOverSavingsPeriod = computed(() => {
        /*
         * A single up front payment covers its OWN term, which is not the period the savings are
         * measured over and must not be assumed to be. It used to return the lump sum whole against
         * however many years the page was showing - so a three year licence compared against one
         * year of savings read as three years of software against one of steel - while costPerMonth
         * divided the same lump by plan.years, which is the savings period rather than the term.
         * Two different wrong readings of one number, and both are a single constant away from
         * being published.
         */
        if(plan.whichPlan === "MULTI_YEAR"){
            const term = multiYearTermYears();

            return term === null ? null : plan.fullPriceMultiYear*(plan.years/term);
        }

        const annualPrice = annualPriceForPlan();

        if(annualPrice === null){
            return null;
        }

        //Only the first year is discounted, the rest renew at full price
        return (annualPrice*fractionalPrice) + ((plan.years - 1) * annualPrice);
    });

    /**
     * Return on investment proper: what the savings are worth over and above the software,
     * divided by the software. Reported as "1:31", i.e. every dollar spent returns 31 on top.
     *
     * Null whenever there is no honest ratio to print - an unrecognised plan, a zero price,
     * or savings that have not yet covered the cost - so the caller can hide the line rather
     * than render "1:Infinity" or "1:-1".
     */
    const roi = computed(() => {
        const price = priceOverSavingsPeriod.value;

        if(!price || price <= 0 || !Number.isFinite(price)){
            return null;
        }

        const netReturn = savings.value - price;

        if(netReturn <= 0){
            return null;
        }

        return netReturn/price;
    });

    /**
     * "1:31", capped so the top of the slider range cannot claim "1:185".
     */
    const roiDisplay = computed(() => {
        /*
         * Under half a dollar back per dollar spent the ratio rounds to "1:0", which reads as no
         * return when the saving is in fact positive. The low end of the revenue slider gets here;
         * hide the line rather than print a figure that says the opposite of the saving above it.
         */
        if(roi.value === null || Math.round(roi.value) < 1){
            return null;
        }

        if(roi.value > maxCredibleRoi){
            return "1:" + maxCredibleRoi + "+";
        }

        return "1:" + Math.round(roi.value);
    });

    /**
     * The saving as a monthly figure, e.g. "$3,250". The ROI still compares the full savings period
     * against the full cost over that period; only the headline is quoted per month.
     */
    const savingsPerMonth = computed(() => savings.value/(plan.years*monthsPerYear));

    const savingsDisplay = computed(() => {
        //Nearest $10, so the figure does not claim precision the inputs do not have
        return (Math.round(savingsPerMonth.value/10)*10).toLocaleString("en-US");
    });

    /**
     * Every figure shown carries its period.
     */
    const termDisplay = computed(() => "per month");

    /**
     * First year cost per month, for comparing against competitors who all quote monthly.
     * Null for an unrecognised plan.
     */
    const costPerMonth = computed(() => {
        /*
         * Over the term the lump actually buys, and with no first year discount applied: an up
         * front multi-year price IS the discount, so taking another slice off it here quoted a
         * monthly figure nobody could ever pay.
         */
        if(plan.whichPlan === "MULTI_YEAR"){
            const term = multiYearTermYears();

            return term === null ? null : Math.round(plan.fullPriceMultiYear/term/monthsPerYear);
        }

        const annualPrice = annualPriceForPlan();

        if(annualPrice === null){
            return null;
        }

        return Math.round((annualPrice*fractionalPrice)/monthsPerYear);
    });

    /**
     * How many years the up front multi-year price covers.
     *
     * Null when the page has not said, which is the only safe answer: a lump sum is not a price
     * until you know what it buys, and every reading of it that guesses the term is wrong in a
     * direction nobody will notice on the page. The callers hide their figure rather than print
     * one, exactly as they do for an unrecognised plan.
     */
    function multiYearTermYears(){
        const term = Number(plan.multiYearTermYears);

        return Number.isFinite(term) && term > 0 ? term : null;
    }

    /**
     * The recurring plans expressed as one comparable yearly figure. Null when whichPlan is
     * not one of the recognised values, rather than silently reading as free.
     */
    function annualPriceForPlan(){
        if(plan.whichPlan === "ANNUAL"){
            return plan.fullPriceAnnual;
        }
        if(plan.whichPlan === "MONTHLY"){
            return monthsPerYear * plan.fullPriceMonthly;
        }
        if(plan.whichPlan === "WEEKLY"){
            return weeksPerYear * plan.fullPriceWeekly;
        }

        return null;
    }

    /**
     * One decimal place, as a number rather than a string, so half a point of waste reads as "5.5"
     * and a whole one as "6" rather than "6.0".
     */
    function round1(value){
        return Math.round(value*10)/10;
    }

    /**
     * "$65K" under a million, "$1.4M" above it. Compares on the absolute value so a negative
     * amount cannot fall through to the wrong branch.
     */
    function formatMoney(amount){
        //Rounds to the nearest thousand first, so $999,600 is "$1.0M" and not "1000K"
        if(Math.round(Math.abs(amount)/1000) < 1000){
            return Math.round(amount/1000) + "K";
        }

        return (amount/1000000).toFixed(1) + "M";
    }

    return {
        scrapRefundPct,
        steelSectionsPctOfRevenue,
        handNestedYieldPct,
        nestedYieldPct,
        materialRecoveredPct,
        savings,
        savingsPerMonth,
        savingsDisplay,
        termDisplay,
        priceOverSavingsPeriod,
        roi,
        roiDisplay,
        costPerMonth,
    };
}
