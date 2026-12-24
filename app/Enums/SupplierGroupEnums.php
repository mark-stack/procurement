<?php

namespace App\Enums;

enum SupplierGroupEnums: string
{
    /*
     * Meterage
     */
    case STEEL_MERCHANT = 'STEEL_MERCHANT';
    case PURLINS = 'PURLINS';

    /*
     * Bundle
     */
    case FASTENERS = 'FASTENERS';

    /*
     * Area
     */
    case PROFILE_CUTTING = 'PROFILE_CUTTING';

    /*
     * Recognised, never bought. Timber left the catalogue on 2026-10-08 as too rare for an audience of
     * steel fabricators, but a row that names it should be listed as outside the plan rather than as
     * unrecognised. Business::supplierGroupIsCurrentPlan() refuses it, and SupplierGroupCosts::all()
     * leaves it off the cost form because nothing is costed through it.
     */
    case TIMBER_MERCHANT = 'TIMBER_MERCHANT';

    /*
     * Cost only
     *
     * Never a group a product implementation declares, and never what a quote is raised against -
     * aluminium sections are bought through the same steel-merchant flow. It exists so the COST
     * coefficients can differ: see SupplierGroupCosts::forProduct(), which is the only thing that
     * returns it.
     */
    case ALUMINIUM_MERCHANT = 'ALUMINIUM_MERCHANT';
}
