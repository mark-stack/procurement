/*
 * Layout rules for the printed cutting sheet, shared by the drawings and the paginator so the two
 * cannot disagree about how tall a row is.
 *
 * All figures are CSS pixels on an A4 sheet (1123px tall, 794px wide).
 */

//A piece narrower than this share of its bar cannot carry its own label ("12000 (A)" needs ~58px of the ~728px bar)
export const SMALL_CUT_PCT = 9;

//Title line (24) + bar (30) + padding (32)
export const ROW_BASE_HEIGHT = 86;
//The "* Small cuts" line sits under the title when it has to wrap
export const SMALL_CUTS_LINE_HEIGHT = 16;
//"Offcut usage" / "New stock usage" headings, text-xl
export const HEADING_HEIGHT = 28;

/*
 * Pieces too narrow to label, grouped by length and letter - thirty identical 100mm cuts are one
 * instruction to the saw, not thirty.
 */
export function groupSmallCuts(pieces){
    let groups = [];

    pieces.filter(piece => piece.lengthPercentage < SMALL_CUT_PCT).forEach(piece => {
        let group = groups.find(g => g.length === piece.length && g.letter === piece.letter);
        if(group){
            group.count++;
        }else{
            groups.push({length: piece.length, letter: piece.letter, count: 1});
        }
    });

    return groups;
}

//One "*" per run of small pieces, on the first of the run
export function showsStar(pieces, index){
    return pieces[index].lengthPercentage < SMALL_CUT_PCT
        && (index === 0 || pieces[index - 1].lengthPercentage >= SMALL_CUT_PCT);
}

//Extra lines the small-cuts list needs: it shares a half-width column (~45 characters a line) with the title
export function smallCutsExtraHeight(groups){
    if(groups.length === 0){
        return 0;
    }

    let characters = 18 + groups.reduce((sum, g) => sum + String(g.count).length + String(g.length).length + String(g.letter).length + 8, 0);
    let lines = Math.ceil(characters / 45);

    return Math.max(0, lines - 1) * SMALL_CUTS_LINE_HEIGHT;
}
