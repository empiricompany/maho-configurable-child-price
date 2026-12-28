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
            parent::_applyConfigurableOption();
            $this->_applyChildPriceConfigurableOptions();
            $this->_applyCustomOption();
            $this->_applyChildPriceCustomOptionMax();
            $this->_movePriceDataToIndexTable();
            $this->commit();
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }

        try {
            $this->getMirror()->syncAll();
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
        parent::_applyConfigurableOption();
        $this->_applyChildPriceConfigurableOptions();
        $this->_applyCustomOption();
        $this->_applyChildPriceCustomOptionMax();
        $this->_movePriceDataToIndexTable();

        try {
            $this->getMirror()->syncParents(array_values(array_map(intval(...), $entityIds)));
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

        $this->_applyParentCatalogRulesToChildPrices($coaTable);

        $select = $write->select()
            ->from(['coa' => $coaTable], [])
            ->joinLeft(
                ['css' => $this->getTable('cataloginventory/stock_status')],
                'css.product_id = coa.child_id AND css.website_id = coa.website_id',
                [],
            )
            ->columns([
                'entity_id' => 'coa.parent_id',
                'customer_group_id' => 'coa.customer_group_id',
                'website_id' => 'coa.website_id',
                'min_price' => new Maho\Db\Expr($this->_stockAwareAggregateExpression($write, 'MIN', 'coa.price')),
                'max_price' => new Maho\Db\Expr($this->_stockAwareAggregateExpression($write, 'MAX', 'coa.price')),
                'tier_price' => new Maho\Db\Expr($this->_stockAwareAggregateExpression($write, 'MIN', 'coa.tier_price')),
                'group_price' => new Maho\Db\Expr($this->_stockAwareAggregateExpression($write, 'MIN', 'coa.group_price')),
            ])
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
            ->join(
                ['coa' => $coaTable],
                'coa.parent_id = l.parent_id AND coa.child_id = ci.entity_id'
                    . ' AND coa.customer_group_id = ci.customer_group_id'
                    . ' AND coa.website_id = ci.website_id',
                [],
            )
            ->joinLeft(
                ['css' => $this->getTable('cataloginventory/stock_status')],
                'css.product_id = ci.entity_id AND css.website_id = ci.website_id',
                [],
            )
            ->columns([new Maho\Db\Expr($this->_stockAwareAggregateExpression($write, 'MIN', 'ci.price'))])
            ->where('l.parent_id = i.entity_id')
            ->where('ci.customer_group_id = i.customer_group_id')
            ->where('ci.website_id = i.website_id')
            ->where('coa.price = io.min_price')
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
            ->from(['i' => $finalTable], [])
            ->join(['e' => $this->getTable('catalog/product')], 'e.entity_id = i.entity_id', [])
            ->joinLeft(['coa' => $coaTable], 'coa.parent_id = i.entity_id', [])
            ->where('e.type_id = ?', $this->getTypeId())
            ->where('coa.parent_id IS NULL');
        $value = $this->_joinChildPriceModeAttribute($select, 'i.entity_id');
        $select->where($this->_childPriceModeCondition($value));
        $write->query($select->deleteFromSelect('i'));

        $write->delete($copTable);

        return $this;
    }

    /**
     * Apply the active catalog rules of each parent to its children prices in the aggregate table.
     */
    protected function _applyParentCatalogRulesToChildPrices(string $coaTable): static
    {
        $write = $this->getWriteAdapter();
        $select = $write->select()
            ->distinct(true)
            ->from(['rp' => $this->getTable('catalogrule/rule_product')], [
                'product_id',
                'website_id',
                'customer_group_id',
                'rule_product_id',
                'rule_id',
                'action_operator',
                'action_amount',
                'action_stop',
                'sort_order',
            ])
            ->join(
                ['r' => $this->getTable('catalogrule/rule')],
                'r.rule_id = rp.rule_id',
                ['from_date', 'to_date'],
            )
            ->join(
                ['wd' => $this->_getWebsiteDateTable()],
                'wd.website_id = rp.website_id',
                ['website_date'],
            )
            ->join(
                ['coa' => $coaTable],
                'coa.parent_id = rp.product_id AND coa.website_id = rp.website_id'
                    . ' AND coa.customer_group_id = rp.customer_group_id',
                [],
            )
            ->where('r.is_active = ?', 1)
            ->where('r.from_date IS NULL OR r.from_date <= wd.website_date')
            ->where('r.to_date IS NULL OR r.to_date >= wd.website_date')
            ->order(['rp.product_id', 'rp.website_id', 'rp.customer_group_id', 'rp.sort_order', 'rp.rule_product_id']);

        $rulesByScope = [];
        foreach ($write->fetchAll($select) as $row) {
            $scopeKey = (int) $row['product_id'] . '|' . (int) $row['website_id'] . '|' . (int) $row['customer_group_id'];
            $rulesByScope[$scopeKey][] = [
                'operator' => (string) $row['action_operator'],
                'amount' => (float) $row['action_amount'],
                'stop' => (bool) $row['action_stop'],
            ];
        }

        foreach ($rulesByScope as $scopeKey => $rules) {
            [$parentId, $websiteId, $customerGroupId] = array_map(intval(...), explode('|', (string) $scopeKey));
            $children = $write->fetchAll($write->select()
                ->from(['coa' => $coaTable], [
                    'child_id' => 'coa.child_id',
                    'final_price' => 'coa.price',
                    'base_price' => $write->getIfNullSql('coa.group_price', 'ci.price'),
                ])
                ->join(
                    ['ci' => $this->getIdxTable()],
                    'ci.entity_id = coa.child_id AND ci.customer_group_id = coa.customer_group_id'
                        . ' AND ci.website_id = coa.website_id',
                    [],
                )
                ->where('coa.parent_id = ?', $parentId)
                ->where('coa.website_id = ?', $websiteId)
                ->where('coa.customer_group_id = ?', $customerGroupId));
            foreach ($children as $childRow) {
                $rulePrice = (float) $childRow['base_price'];
                foreach ($rules as $rule) {
                    $rulePrice = max(0.0, (float) Mage::helper('catalogrule')->calcPriceRule(
                        $rule['operator'],
                        $rule['amount'],
                        $rulePrice,
                    ));
                    if ($rule['stop']) {
                        break;
                    }
                }
                $rawFinal = (float) $childRow['final_price'];
                $effective = max(0.0, min($rawFinal, $rulePrice));
                if (abs($effective - $rawFinal) <= 0.00005) {
                    continue;
                }
                $write->update(
                    $coaTable,
                    ['price' => $effective],
                    [
                        'parent_id = ?' => $parentId,
                        'child_id = ?' => (int) $childRow['child_id'],
                        'customer_group_id = ?' => $customerGroupId,
                        'website_id = ?' => $websiteId,
                    ],
                );
            }
        }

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
            )
            ->joinLeft(
                ['css' => $this->getTable('cataloginventory/stock_status')],
                'css.product_id = ci.entity_id AND css.website_id = ci.website_id',
                [],
            );
        $basePrice = $this->_getChildBasePriceExpression($select, 'l.parent_id');
        $childMaxPrice = $basePrice . ' + '
            . $write->getIfNullSql('ov.max_price', 0) . ' + '
            . $write->getIfNullSql('os.max_price', 0);
        $availableMax = 'MAX(' . $write->getCheckSql('css.stock_status = 1', $childMaxPrice, 'NULL') . ')';
        $availableCount = 'SUM(' . $write->getCheckSql('css.stock_status = 1', '1', '0') . ')';
        $select
            ->columns([
                'parent_id' => 'l.parent_id',
                'customer_group_id' => 'ci.customer_group_id',
                'website_id' => 'ci.website_id',
                'max_price' => new Maho\Db\Expr(
                    'CASE WHEN ' . $availableCount . ' > 0 THEN ' . $availableMax
                    . ' ELSE MAX(' . $childMaxPrice . ') END',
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
        $write->delete($this->_getConfigurableOptionAggregateTable());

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
        $basePrice = $this->_getChildBasePriceExpression($perOption, 'l.parent_id');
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
        $basePrice = $this->_getChildBasePriceExpression($select, 'l.parent_id');
        $maxPriceRound = $write->getRoundSql("{$basePrice} * {$optPriceValue} / 100.0", 4);
        $maxPriceExpr = $write->getCheckSql("{$optPriceType} = 'fixed'", $optFixedValue, $maxPriceRound);
        $select->columns([
            'max_price' => new Maho\Db\Expr("SUM($maxPriceExpr)"),
        ]);

        return $select;
    }

    /**
     * Join the child aggregate price already adjusted by the parent catalog rules.
     */
    private function _getChildBasePriceExpression(
        Maho\Db\Select $select,
        string $parentExpression,
    ): string {
        $write = $this->getWriteAdapter();
        $select->joinLeft(
            ['coa' => $this->_getConfigurableOptionAggregateTable()],
            "coa.parent_id = {$parentExpression}"
                . ' AND coa.child_id = ci.entity_id'
                . ' AND coa.customer_group_id = ci.customer_group_id'
                . ' AND coa.website_id = ci.website_id',
            [],
        );

        return (string) $write->getCheckSql(
            'coa.price IS NOT NULL',
            'coa.price',
            'ci.final_price',
        );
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

    /**
     * Aggregate over in-stock children when at least one is in stock, otherwise over all children.
     */
    protected function _stockAwareAggregateExpression(Maho\Db\Adapter\AdapterInterface $write, string $function, string $column): string
    {
        $available = $write->getCheckSql('css.stock_status = 1', $column, 'NULL');
        $availableCount = 'SUM(' . $write->getCheckSql('css.stock_status = 1', '1', '0') . ')';
        return 'CASE WHEN ' . $availableCount . ' > 0'
            . " THEN {$function}({$available})"
            . " ELSE {$function}({$column}) END";
    }

    protected function getWriteAdapter(): Maho\Db\Adapter\AdapterInterface
    {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        return $helper->getWriteConnection();
    }

    protected function getMirror(): MM_ConfigurableChildPrice_Service_Parent_Price_Mirror
    {
        $mirror = Mage::getService('configurablechildprice/parent_price_mirror');
        if (!$mirror instanceof MM_ConfigurableChildPrice_Service_Parent_Price_Mirror) {
            throw new \RuntimeException('The parent price mirror service is not available.');
        }
        return $mirror;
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
