<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Resource_Product_Indexer_Price_Configurable extends Mage_Catalog_Model_Resource_Product_Indexer_Price_Configurable
{
    #[\Override]
    public function reindexAll(): static
    {
        if (!$this->_hasChildPriceProducts(null)) {
            return parent::reindexAll();
        }

        $this->useIdxTable(true);
        $this->beginTransaction();
        try {
            $this->_prepareFinalPriceData();
            $this->_applyChildPriceConfigurableOptions();
            $this->_applyCustomOption();
            $this->_applyChildPriceCustomOptionMax();
            $this->_applyParentDeltaConfigurableOptions();
            $this->_movePriceDataToIndexTable();
            $this->commit();
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }

        try {
            (new MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncAll();
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
        return $this;
    }

    /**
     * @param array<int> $entityIds the product IDs
     */
    #[\Override]
    public function reindexEntity(array $entityIds): static
    {
        if (!$this->_hasChildPriceProducts($entityIds)) {
            return parent::reindexEntity($entityIds);
        }

        $this->_prepareFinalPriceData($entityIds);
        $this->_applyChildPriceConfigurableOptions();
        $this->_applyCustomOption();
        $this->_applyChildPriceCustomOptionMax();
        $this->_applyParentDeltaConfigurableOptions();
        $this->_movePriceDataToIndexTable();

        try {
            (new MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents(array_values(array_map(intval(...), $entityIds)));
        } catch (\Throwable $e) {
            Mage::logException($e);
        }

        return $this;
    }

    /**
     * @param array<int>|null $entityIds the configurable product IDs to inspect, or null for all configurable products
     */
    protected function _hasChildPriceProducts(?array $entityIds): bool
    {
        $write = $this->getWriteAdapter();
        $select = $write->select()
            ->from(['e' => $this->getTable('catalog/product')], ['entity_id'])
            ->where('e.type_id = ?', $this->getTypeId())
            ->limit(1);
        if (!empty($entityIds)) {
            $select->where('e.entity_id IN(?)', $entityIds);
        }
        $value = $this->_joinChildPriceModeAttribute($select, 'e.entity_id');
        $select->where($this->_childPriceModeCondition($value));

        return (bool) $write->fetchOne($select);
    }

    /**
     * Aggregate the enabled child prices from the current index table and apply them to child-mode parents.
     */
    protected function _applyChildPriceConfigurableOptions(): static
    {
        $write = $this->getWriteAdapter();
        $finalTable = $this->_getDefaultFinalPriceTable();
        $coaTable = $this->_getConfigurableOptionAggregateTable();
        $copTable = $this->_getConfigurableOptionPriceTable();
        $idxTable = $this->getIdxTable();

        $this->_prepareConfigurableOptionAggregateTable();
        $this->_prepareConfigurableOptionPriceTable();

        $select = $write->select()
            ->from(['ci' => $idxTable], [])
            ->join(
                ['l' => $this->getTable('catalog/product_super_link')],
                'l.product_id = ci.entity_id',
                [],
            )
            ->join(
                ['f' => $finalTable],
                'f.entity_id = l.parent_id AND f.customer_group_id = ci.customer_group_id'
                    . ' AND f.website_id = ci.website_id',
                [],
            )
            ->join(
                ['le' => $this->getTable('catalog/product')],
                'le.entity_id = ci.entity_id',
                [],
            )
            ->columns([
                'parent_id' => 'l.parent_id',
                'child_id' => 'ci.entity_id',
                'customer_group_id' => 'ci.customer_group_id',
                'website_id' => 'ci.website_id',
                'price' => 'ci.final_price',
                'tier_price' => 'ci.tier_price',
                'group_price' => 'ci.group_price',
            ])
            ->where('le.required_options = 0');
        $value = $this->_joinChildPriceModeAttribute($select, 'f.entity_id');
        $select->where($this->_childPriceModeCondition($value));
        $select->group(['l.parent_id', 'ci.entity_id', 'ci.customer_group_id', 'ci.website_id']);
        $write->query($select->insertFromSelect($coaTable));

        $select = $write->select()
            ->from(
                ['coa' => $coaTable],
                [
                    'entity_id' => 'coa.parent_id',
                    'customer_group_id',
                    'website_id',
                    'min_price' => new Maho\Db\Expr('MIN(coa.price)'),
                    'max_price' => new Maho\Db\Expr('MAX(coa.price)'),
                    'tier_price' => new Maho\Db\Expr('MIN(coa.tier_price)'),
                    'group_price' => new Maho\Db\Expr('MIN(coa.group_price)'),
                ],
            )
            ->group(['coa.parent_id', 'coa.customer_group_id', 'coa.website_id']);
        $write->query($select->insertFromSelect($copTable));

        $select = $write->select()
            ->join(
                ['io' => $copTable],
                'i.entity_id = io.entity_id AND i.customer_group_id = io.customer_group_id'
                    . ' AND i.website_id = io.website_id',
                [],
            )
            ->columns([
                'price' => new Maho\Db\Expr('io.min_price'),
                'min_price' => new Maho\Db\Expr('io.min_price'),
                'max_price' => new Maho\Db\Expr('io.max_price'),
                'tier_price' => new Maho\Db\Expr('io.tier_price'),
                'base_tier' => new Maho\Db\Expr('io.tier_price'),
                'group_price' => new Maho\Db\Expr('io.group_price'),
                'base_group_price' => new Maho\Db\Expr('io.group_price'),
            ]);
        $write->query($select->crossUpdateFromSelect(['i' => $finalTable]));

        $origSelect = $write->select()
            ->from(['ci' => $idxTable], [])
            ->join(
                ['l' => $this->getTable('catalog/product_super_link')],
                'l.product_id = ci.entity_id',
                [],
            )
            ->join(
                ['le' => $this->getTable('catalog/product')],
                'le.entity_id = ci.entity_id',
                [],
            )
            ->columns([new Maho\Db\Expr('MIN(ci.price)')])
            ->where('l.parent_id = i.entity_id')
            ->where('ci.customer_group_id = i.customer_group_id')
            ->where('ci.website_id = i.website_id')
            ->where('ci.final_price = io.min_price')
            ->where('le.required_options = 0');

        $select = $write->select()
            ->join(
                ['io' => $copTable],
                'i.entity_id = io.entity_id AND i.customer_group_id = io.customer_group_id'
                    . ' AND i.website_id = io.website_id',
                [],
            )
            ->columns(['orig_price' => new Maho\Db\Expr('(' . $origSelect->assemble() . ')')]);
        $write->query($select->crossUpdateFromSelect(['i' => $finalTable]));

        $select = $write->select()
            ->join(['wd' => $this->_getWebsiteDateTable()], 'i.website_id = wd.website_id', []);
        $value = $this->_joinChildPriceModeAttribute($select, 'i.entity_id');
        $select->where($this->_childPriceModeCondition($value));
        Mage::dispatchEvent('prepare_catalog_product_price_index_table', [
            'index_table' => ['i' => $finalTable],
            'select' => $select,
            'entity_id' => 'i.entity_id',
            'customer_group_id' => 'i.customer_group_id',
            'website_id' => 'i.website_id',
            'website_date' => 'wd.website_date',
            'update_fields' => ['price', 'min_price', 'max_price'],
        ]);

        $select = $write->select()
            ->from(['i' => $finalTable], [])
            ->join(['e' => $this->getTable('catalog/product')], 'e.entity_id = i.entity_id', [])
            ->joinLeft(['coa' => $coaTable], 'coa.parent_id = i.entity_id', [])
            ->where('e.type_id = ?', $this->getTypeId())
            ->where('coa.parent_id IS NULL');
        $value = $this->_joinChildPriceModeAttribute($select, 'i.entity_id');
        $select->where($this->_childPriceModeCondition($value));
        $write->query($select->deleteFromSelect('i'));

        $write->delete($coaTable);
        $write->delete($copTable);

        return $this;
    }

    /**
     * Recompute max_price for child-mode parents with custom options from each child's own final price.
     */
    protected function _applyChildPriceCustomOptionMax(): static
    {
        $write = $this->getWriteAdapter();
        $finalTable = $this->_getDefaultFinalPriceTable();
        $idxTable = $this->getIdxTable();

        $valueOptionMax = $this->_getChildPriceValueOptionMaxSelect($write);
        $singleOptionMax = $this->_getChildPriceSingleOptionMaxSelect($write);

        $select = $write->select()
            ->from(['ci' => $idxTable], [])
            ->join(
                ['l' => $this->getTable('catalog/product_super_link')],
                'l.product_id = ci.entity_id',
                [],
            )
            ->join(
                ['le' => $this->getTable('catalog/product')],
                'le.entity_id = ci.entity_id',
                [],
            )
            ->joinLeft(
                ['ov' => $valueOptionMax],
                'ov.parent_id = l.parent_id AND ov.child_id = ci.entity_id'
                    . ' AND ov.customer_group_id = ci.customer_group_id AND ov.website_id = ci.website_id',
                [],
            )
            ->joinLeft(
                ['os' => $singleOptionMax],
                'os.parent_id = l.parent_id AND os.child_id = ci.entity_id'
                    . ' AND os.customer_group_id = ci.customer_group_id AND os.website_id = ci.website_id',
                [],
            )
            ->join(
                ['wd' => $this->_getWebsiteDateTable()],
                'wd.website_id = ci.website_id',
                [],
            );
        $basePrice = $this->_getChildBasePriceExpression($select, 'l.parent_id', 'wd.website_date');
        $select
            ->columns([
                'parent_id' => 'l.parent_id',
                'customer_group_id' => 'ci.customer_group_id',
                'website_id' => 'ci.website_id',
                'max_price' => new Maho\Db\Expr(
                    'MAX(' . $basePrice . ' + '
                    . $write->getIfNullSql('ov.max_price', 0) . ' + '
                    . $write->getIfNullSql('os.max_price', 0) . ')',
                ),
            ])
            ->where('le.required_options = 0')
            ->group(['l.parent_id', 'ci.customer_group_id', 'ci.website_id']);
        $value = $this->_joinChildPriceModeAttribute($select, 'l.parent_id');
        $select->where($this->_childPriceModeCondition($value));

        $update = $write->select()
            ->join(
                ['cm' => $select],
                'i.entity_id = cm.parent_id AND i.customer_group_id = cm.customer_group_id'
                    . ' AND i.website_id = cm.website_id',
                [],
            )
            ->columns(['max_price' => new Maho\Db\Expr('cm.max_price')]);
        $write->query($update->crossUpdateFromSelect(['i' => $finalTable]));

        return $this;
    }

    /**
     * Maximum sum of options with values for each child and parent.
     */
    protected function _getChildPriceValueOptionMaxSelect(Maho\Db\Adapter\AdapterInterface $write): Maho\Db\Select
    {
        $perOption = $write->select()
            ->from(['ci' => $this->getIdxTable()], [])
            ->join(
                ['l' => $this->getTable('catalog/product_super_link')],
                'l.product_id = ci.entity_id',
                [],
            )
            ->join(
                ['le' => $this->getTable('catalog/product')],
                'le.entity_id = ci.entity_id',
                [],
            )
            ->join(
                ['cw' => $this->getTable('core/website')],
                'cw.website_id = ci.website_id',
                [],
            )
            ->join(
                ['csg' => $this->getTable('core/store_group')],
                'csg.group_id = cw.default_group_id',
                [],
            )
            ->join(
                ['o' => $this->getTable('catalog/product_option')],
                'o.product_id = l.parent_id',
                ['option_id'],
            )
            ->join(
                ['ot' => $this->getTable('catalog/product_option_type_value')],
                'ot.option_id = o.option_id',
                [],
            )
            ->join(
                ['otpd' => $this->getTable('catalog/product_option_type_price')],
                'otpd.option_type_id = ot.option_type_id AND otpd.store_id = 0',
                [],
            )
            ->joinLeft(
                ['otps' => $this->getTable('catalog/product_option_type_price')],
                'otps.option_type_id = otpd.option_type_id AND otps.store_id = csg.default_store_id',
                [],
            )
            ->join(
                ['cwd' => $this->_getWebsiteDateTable()],
                'cwd.website_id = ci.website_id',
                [],
            )
            ->columns([
                'parent_id' => 'l.parent_id',
                'child_id' => 'ci.entity_id',
                'customer_group_id' => 'ci.customer_group_id',
                'website_id' => 'ci.website_id',
            ])
            ->where('le.required_options = 0')
            ->group(['l.parent_id', 'ci.entity_id', 'ci.customer_group_id', 'ci.website_id', 'o.option_id']);

        $optPriceType = $write->getCheckSql('otps.option_type_price_id > 0', 'otps.price_type', 'otpd.price_type');
        $optPriceValue = $write->getCheckSql('otps.option_type_price_id > 0', 'otps.price', 'otpd.price');
        $optFixedValue = $write->getCheckSql(
            'otps.option_type_price_id > 0',
            'otps.price',
            $write->getRoundSql('otpd.price * cwd.rate', 4),
        );
        $basePrice = $this->_getChildBasePriceExpression($perOption, 'l.parent_id', 'cwd.website_date');
        $maxPriceRound = $write->getRoundSql("{$basePrice} * {$optPriceValue} / 100.0", 4);
        $maxPriceExpr = $write->getCheckSql("{$optPriceType} = 'fixed'", $optFixedValue, $maxPriceRound);
        $perOption->columns([
            'max_price' => $write->getCheckSql(
                "(MIN(o.type)='radio' OR MIN(o.type)='drop_down')",
                "MAX($maxPriceExpr)",
                "SUM($maxPriceExpr)",
            ),
        ]);

        return $write->select()
            ->from(['po' => $perOption], [
                'parent_id',
                'child_id',
                'customer_group_id',
                'website_id',
                'max_price' => 'SUM(po.max_price)',
            ])
            ->group(['po.parent_id', 'po.child_id', 'po.customer_group_id', 'po.website_id']);
    }

    /**
     * Maximum sum of options without values for each child and parent.
     */
    protected function _getChildPriceSingleOptionMaxSelect(Maho\Db\Adapter\AdapterInterface $write): Maho\Db\Select
    {
        $select = $write->select()
            ->from(['ci' => $this->getIdxTable()], [])
            ->join(
                ['l' => $this->getTable('catalog/product_super_link')],
                'l.product_id = ci.entity_id',
                [],
            )
            ->join(
                ['le' => $this->getTable('catalog/product')],
                'le.entity_id = ci.entity_id',
                [],
            )
            ->join(
                ['cw' => $this->getTable('core/website')],
                'cw.website_id = ci.website_id',
                [],
            )
            ->join(
                ['csg' => $this->getTable('core/store_group')],
                'csg.group_id = cw.default_group_id',
                [],
            )
            ->join(
                ['o' => $this->getTable('catalog/product_option')],
                'o.product_id = l.parent_id',
                [],
            )
            ->join(
                ['opd' => $this->getTable('catalog/product_option_price')],
                'opd.option_id = o.option_id AND opd.store_id = 0',
                [],
            )
            ->joinLeft(
                ['ops' => $this->getTable('catalog/product_option_price')],
                'ops.option_id = opd.option_id AND ops.store_id = csg.default_store_id',
                [],
            )
            ->join(
                ['cwd' => $this->_getWebsiteDateTable()],
                'cwd.website_id = ci.website_id',
                [],
            )
            ->columns([
                'parent_id' => 'l.parent_id',
                'child_id' => 'ci.entity_id',
                'customer_group_id' => 'ci.customer_group_id',
                'website_id' => 'ci.website_id',
            ])
            ->where('le.required_options = 0')
            ->group(['l.parent_id', 'ci.entity_id', 'ci.customer_group_id', 'ci.website_id']);

        $optPriceType = $write->getCheckSql('ops.option_price_id > 0', 'ops.price_type', 'opd.price_type');
        $optPriceValue = $write->getCheckSql('ops.option_price_id > 0', 'ops.price', 'opd.price');
        $optFixedValue = $write->getCheckSql(
            'ops.option_price_id > 0',
            'ops.price',
            $write->getRoundSql('opd.price * cwd.rate', 4),
        );
        $basePrice = $this->_getChildBasePriceExpression($select, 'l.parent_id', 'cwd.website_date');
        $maxPriceRound = $write->getRoundSql("{$basePrice} * {$optPriceValue} / 100.0", 4);
        $maxPriceExpr = $write->getCheckSql("{$optPriceType} = 'fixed'", $optFixedValue, $maxPriceRound);
        $select->columns([
            'max_price' => new Maho\Db\Expr("SUM($maxPriceExpr)"),
        ]);

        return $select;
    }

    /**
     * Join the parent catalog rule price for the selected website date and return the child base price expression.
     */
    private function _getChildBasePriceExpression(
        Maho\Db\Select $select,
        string $parentExpression,
        string $websiteDateExpression,
    ): string {
        $write = $this->getWriteAdapter();
        $select->joinLeft(
            ['rp' => $this->getTable('catalogrule/rule_product_price')],
            "rp.product_id = {$parentExpression}"
                . ' AND rp.website_id = ci.website_id'
                . ' AND rp.customer_group_id = ci.customer_group_id'
                . " AND rp.rule_date = {$websiteDateExpression}",
            [],
        );

        return (string) $write->getCheckSql(
            'rp.rule_price IS NOT NULL AND rp.rule_price < ci.final_price',
            'rp.rule_price',
            'ci.final_price',
        );
    }

    /**
     * Apply the core configurable option deltas to the parents that use the parent price mode.
     */
    protected function _applyParentDeltaConfigurableOptions(): static
    {
        $write = $this->getWriteAdapter();
        $coaTable = $this->_getConfigurableOptionAggregateTable();
        $copTable = $this->_getConfigurableOptionPriceTable();

        $this->_prepareConfigurableOptionAggregateTable();
        $this->_prepareConfigurableOptionPriceTable();

        $select = $write->select()
            ->from(['i' => $this->_getDefaultFinalPriceTable()], [])
            ->join(
                ['l' => $this->getTable('catalog/product_super_link')],
                'l.parent_id = i.entity_id',
                ['parent_id', 'product_id'],
            )
            ->columns(['customer_group_id', 'website_id'], 'i')
            ->join(
                ['a' => $this->getTable('catalog/product_super_attribute')],
                'l.parent_id = a.product_id',
                [],
            )
            ->join(
                ['cp' => $this->getValueTable('catalog/product', 'int')],
                'l.product_id = cp.entity_id AND cp.attribute_id = a.attribute_id AND cp.store_id = 0',
                [],
            )
            ->joinLeft(
                ['apd' => $this->getTable('catalog/product_super_attribute_pricing')],
                'a.product_super_attribute_id = apd.product_super_attribute_id'
                    . ' AND apd.website_id = 0 AND ' . $write->getCastToTextSql('cp.value') . ' = apd.value_index',
                [],
            )
            ->joinLeft(
                ['apw' => $this->getTable('catalog/product_super_attribute_pricing')],
                'a.product_super_attribute_id = apw.product_super_attribute_id'
                    . ' AND apw.website_id = i.website_id AND '
                    . $write->getCastToTextSql('cp.value') . ' = apw.value_index',
                [],
            )
            ->join(
                ['le' => $this->getTable('catalog/product')],
                'le.entity_id = l.product_id',
                [],
            )
            ->where('le.required_options = 0')
            ->group(['l.parent_id', 'i.customer_group_id', 'i.website_id', 'l.product_id']);
        $value = $this->_joinChildPriceModeAttribute($select, 'i.entity_id');
        $select->where($this->_parentPriceModeCondition($value));
        $this->_addWebsiteJoinToSelect($select, true, 'i.website_id');
        $this->_addProductWebsiteJoinToSelect($select, 'cw.website_id', 'le.entity_id');

        $priceExpression = $write->getCheckSql('apw.value_id IS NOT NULL', 'apw.pricing_value', 'apd.pricing_value');
        $percentExpr = $write->getCheckSql('apw.value_id IS NOT NULL', 'apw.is_percent', 'apd.is_percent');
        $roundExpr = $write->getRoundSql("i.price * {$priceExpression} / 100.0", 4);
        $roundPriceExpr = $write->getCheckSql("{$percentExpr} = 1", $roundExpr, $priceExpression);
        $priceColumn = $write->getCheckSql("{$priceExpression} IS NULL", '0', $roundPriceExpr);
        $priceColumn = new Maho\Db\Expr("SUM({$priceColumn})");

        $tierPrice = $priceExpression;
        $tierRoundPriceExp = $write->getCheckSql("{$percentExpr} = 1", $roundExpr, $tierPrice);
        $tierPriceExp = $write->getCheckSql("{$tierPrice} IS NULL", '0', $tierRoundPriceExp);
        $tierPriceColumn = $write->getCheckSql('MIN(i.tier_price) IS NOT NULL', "SUM({$tierPriceExp})", 'NULL');

        $groupPrice = $priceExpression;
        $groupRoundPriceExp = $write->getCheckSql("{$percentExpr} = 1", $roundExpr, $groupPrice);
        $groupPriceExp = $write->getCheckSql("{$groupPrice} IS NULL", '0', $groupRoundPriceExp);
        $groupPriceColumn = $write->getCheckSql('MIN(i.group_price) IS NOT NULL', "SUM({$groupPriceExp})", 'NULL');

        $select->columns([
            'price' => $priceColumn,
            'tier_price' => $tierPriceColumn,
            'group_price' => $groupPriceColumn,
        ]);

        $statusCond = $write->quoteInto(' = ?', Mage_Catalog_Model_Product_Status::STATUS_ENABLED);
        $this->_addAttributeToSelect($select, 'status', 'le.entity_id', 'cs.store_id', $statusCond);

        $query = $select->insertFromSelect($coaTable);
        $write->query($query);

        $select = $write->select()
            ->from(
                [$coaTable],
                [
                    'parent_id',
                    'customer_group_id',
                    'website_id',
                    'MIN(price)',
                    'MAX(price)',
                    'MIN(tier_price)',
                    'MIN(group_price)',
                ],
            )
            ->group(['parent_id', 'customer_group_id', 'website_id']);

        $query = $select->insertFromSelect($copTable);
        $write->query($query);

        $table = ['i' => $this->_getDefaultFinalPriceTable()];
        $select = $write->select()
            ->join(
                ['io' => $copTable],
                'i.entity_id = io.entity_id AND i.customer_group_id = io.customer_group_id'
                    . ' AND i.website_id = io.website_id',
                [],
            );
        $select->columns([
            'min_price' => new Maho\Db\Expr('i.min_price + io.min_price'),
            'max_price' => new Maho\Db\Expr('i.max_price + io.max_price'),
            'tier_price' => $write->getCheckSql('i.tier_price IS NOT NULL', 'i.tier_price + io.tier_price', 'NULL'),
            'group_price' => $write->getCheckSql(
                'i.group_price IS NOT NULL',
                'i.group_price + io.group_price',
                'NULL',
            ),
        ]);

        $query = $select->crossUpdateFromSelect($table);
        $write->query($query);

        $select = $write->select()
            ->from($table)
            ->join(
                ['e' => $this->getTable('catalog/product')],
                'e.entity_id = i.entity_id',
                [],
            )
            ->joinLeft(
                ['coa' => $coaTable],
                'coa.parent_id = i.entity_id',
                [],
            )
            ->where('e.type_id = ?', $this->getTypeId())
            ->where('coa.parent_id IS NULL');
        $value = $this->_joinChildPriceModeAttribute($select, 'i.entity_id');
        $select->where($this->_parentPriceModeCondition($value));

        $query = $select->deleteFromSelect('i');
        $write->query($query);

        $write->delete($coaTable);
        $write->delete($copTable);

        return $this;
    }

    /**
     * Join the global product mode attribute for $entityExpression and return its value expression.
     */
    protected function _joinChildPriceModeAttribute(Maho\Db\Select $select, string $entityExpression): string
    {
        $alias = 'ta_configurable_child_price_mode';
        $attribute = $this->_getAttribute(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE);
        $table = $attribute->getBackend()->getTable();
        if (!is_string($table) || $table === '') {
            throw new \RuntimeException('The product mode attribute table is not available.');
        }
        $select->joinLeft(
            [$alias => $table],
            "{$alias}.entity_id = {$entityExpression} AND {$alias}.attribute_id = "
                . (int) $attribute->getId() . ' AND ' . $alias . '.store_id = 0',
            [],
        );
        return "{$alias}.value";
    }

    protected function getWriteAdapter(): Maho\Db\Adapter\AdapterInterface
    {
        $write = $this->_getWriteAdapter();
        if (!$write instanceof Maho\Db\Adapter\AdapterInterface) {
            throw new \RuntimeException('Database write connection is not available.');
        }
        return $write;
    }

    protected function _childPriceModeCondition(string $valueExpression): string
    {
        if (Mage::helper('configurablechildprice')->isEnabled()) {
            return "({$valueExpression} IS NULL OR {$valueExpression} <> "
                . MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT . ')';
        }
        return "{$valueExpression} = " . MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD;
    }

    protected function _parentPriceModeCondition(string $valueExpression): string
    {
        if (Mage::helper('configurablechildprice')->isEnabled()) {
            return "{$valueExpression} = " . MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT;
        }
        return "({$valueExpression} IS NULL OR {$valueExpression} <> "
            . MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD . ')';
    }
}
