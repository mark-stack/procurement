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
     * Cost only
     *
     * Never a group a product implementation declares, and never what a quote is raised against -
     * aluminium sections are bought through the same steel-merchant flow. It exists so the COST
     * coefficients can differ: see SupplierGroupCosts::forProduct(), which is the only thing that
     * returns it.
     */
    case ALUMINIUM_MERCHANT = 'ALUMINIUM_MERCHANT';
}
