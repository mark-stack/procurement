import moment from "moment";

/**
 * The one place a length gets its unit.
 *
 * Every length in the app is held in millimetres: the importer converts whatever the sheet said
 * (see CsvService::normalisedLength) and every stock length, cut and offcut is stored as such.
 * A product's nominal_units is a catalogue label, not the unit of these numbers, so screens used
 * to label some figures from it and hard-code "mm" on the rest - one item could read "6,000 mm"
 * in one column and "6,000 m" in the next. Nothing should write a length's unit by hand; use
 * these, so a figure is "mm" when it is a part or a bar and "m" only when it is a running total.
 */
function formatMm(value, decimals = 0) {
    return (Number(value) || 0).toLocaleString(undefined, {maximumFractionDigits: decimals}) + " mm";
}

/** A running total, given in millimetres and shown in metres to two places at most unless asked otherwise. */
function formatMetres(valueMm, decimals = 2) {
    return ((Number(valueMm) || 0) / 1000).toLocaleString(undefined, {maximumFractionDigits: decimals}) + " m";
}

export default {
    mm: formatMm,
    metres: formatMetres,
    /**
     * What to buy from one supplier group: a line per stock length, and a line per pack for bundled
     * material such as fasteners.
     *
     * Read by the Nesting page's Order list modal, whose Copy button is how the list leaves the
     * screen and reaches a merchant. Only things to buy go in here - what could not be put on the
     * list is orderListWarnings(), which is shown beside it and never copied into a mail.
     */
    orderListLines(batchGroup) {
        const lines = [];

        Object.values(batchGroup ?? {}).forEach(item => {
            const description = item.product_derived_label;

            if(item.algo === 'METERAGE'){
                (item.nested?.orderList ?? []).forEach(bar => {
                    lines.push(" - " + description + ": " + bar.count + "x " + formatMm(bar.result));
                });
            }

            if(item.algo === 'BUNDLE'){
                Object.entries(item.nested?.boxes ?? {}).forEach(([size, count]) => {
                    if(count > 0){
                        lines.push(" - " + description + ": " + count + "x pack of " + parseInt(size).toLocaleString());
                    }
                });
            }
        });

        return lines;
    },
    /**
     * The stock lengths the business holds on its own shelves, which the nest needs but the order leaves out.
     * Said beside the list so a section that is cut from the shelf does not read as one nobody remembered.
     */
    orderListFromWorkshop(batchGroup) {
        const lines = [];

        Object.values(batchGroup ?? {}).forEach(item => {
            (item.nested?.fromWorkshop ?? []).forEach(bar => {
                lines.push(item.product_derived_label + ": " + bar.count + "x " + formatMm(bar.result));
            });
        });

        return lines;
    },
    /**
     * What this group's list is missing, so a list that reads complete is not mistaken for one.
     *
     * A cut longer than any stock length is in no bar; sheet material has no nest yet; and a bundle
     * with no pack size on sale buys nothing. Each is a part somebody has to order another way.
     */
    orderListWarnings(batchGroup) {
        const warnings = [];

        Object.values(batchGroup ?? {}).forEach(item => {
            const description = item.product_derived_label;

            if(item.algo === 'METERAGE'){
                (item.nested?.tooLong ?? []).forEach(unfit => {
                    warnings.push(description + ": a " + formatMm(unfit.length) + " cut is longer than any stock length, so it is NOT on this list");
                });
            }

            if(item.algo === 'AREA'){
                warnings.push(description + ": sheet material is not nested yet, so it is NOT on this list");
            }

            if(item.algo === 'BUNDLE' && Object.values(item.nested?.boxes ?? {}).every(count => !count)){
                warnings.push(description + ": no pack size is on sale, so nothing is on this list for it");
            }
        });

        return warnings;
    },
    capitalizeWords(input) {
        return input.replace(/\b\w/g, char => char.toUpperCase());
    },
    supplierGroupLabel(supplierGroup) {
        /**
         * A supplier group reaches the front end as its enum name - STEEL_MERCHANT - which is the
         * key everything else is stored and posted under, so it stays as it is. This is purely how
         * it gets read: "Steel merchant", in the sentence case the rest of the app labels in.
         */
        if(!supplierGroup){
            return "";
        }

        let words = supplierGroup.replace(/_/g, " ").trim().toLowerCase();

        return words.charAt(0).toUpperCase() + words.slice(1);
    },
    certificateDetail(certificate) {
        /**
         * One entry of a certificate trail as a line of text.
         *
         * Both trails - the new stock a batch bought, and the ancestry behind a reused offcut -
         * arrive in the same shape from Batch: a written reference, attached certificate files, or
         * both. Either on its own is a complete answer, so an order certified only by an attached
         * PDF has to read as certified here rather than as a supplier name against nothing.
         */
        const parts = [];

        if(certificate?.material_cert_numbers){
            parts.push(certificate.material_cert_numbers);
        }

        (certificate?.material_cert_files ?? []).forEach(file => parts.push(file.filename));

        return parts.join(", ");
    },
    cropText(text, maxLength = 25) {
        if (text.length > maxLength) {
            return text.substring(0, maxLength) + "..";
        }
        return text;
    },
    daysUntilNearestCriticalPathDeadline(projects){
        /**
         Integer days until quote deadline of earliest project.
         Can be negative if it's passed.
         */
        let arrayOfTimestamps = [];
        Object.values(projects).forEach(project => {
            arrayOfTimestamps.push(project.criticalPathDeadline);
        });

        const moments = arrayOfTimestamps.map(ts => moment(ts));
        const earliestDate = moment.min(moments);

        return earliestDate.startOf('day').diff(moment().startOf('day'), 'days');
    },
    criticalPathDeadlineMessage(projects,nestingStage){
        let message = "";

        let daysUntilNearestCriticalPathDeadline = this.daysUntilNearestCriticalPathDeadline(projects);

        //In the past
        if(daysUntilNearestCriticalPathDeadline < 0){
            message = "The critical path deadline was " + (0 - daysUntilNearestCriticalPathDeadline) + " day"+ (daysUntilNearestCriticalPathDeadline > 1 ? 's' : '') +" ago. You should quote/order this batch today.";
        }
        //Today
        else if(daysUntilNearestCriticalPathDeadline === 0){
            message = "The critical path deadline is today. Quote/order this batch.";
        }
        //Future
        if(daysUntilNearestCriticalPathDeadline > 0){
            if(nestingStage){
                message = "Wait " + daysUntilNearestCriticalPathDeadline + " days to allow for more possible materials (Wait for critical path)";
            }
        }

        return message;
    },
    getUniqueRef(index,total){
        /**
         * Reference like (A).
         * Only display if multiple projects
         */

        let ref = "";
        let letter = "";

        switch (index) {
            case 0:
                letter = "A";
                break;
            case 1:
                letter = "B";
                break;
            case 2:
                letter = "C";
                break;
            case 3:
                letter = "D";
                break;
            case 4:
                letter = "E";
                break;
            case 5:
                letter = "F";
                break;
            case 6:
                letter = "G";
                break;
            case 7:
                letter = "H";
                break;
            case 8:
                letter = "I";
                break;
            case 9:
                letter = "J";
                break;
            case 10:
                letter = "K";
                break;
        }

        if(total > 0){
            ref = "("+letter+")";
        }

        return ref;
    },
    isYourProject(project,userId){
        return project.user_id == userId;
    },
    atLeastOneProjectIsYours(projects,userId){
        let atLeastOneProjectIsYours = false;

        Object.values(projects).forEach(project => {
            if(project.user_id == userId){
                atLeastOneProjectIsYours = true;
            }
        });

        return atLeastOneProjectIsYours;
    },
}
