<?php
declare(strict_types=1);

$attrs = '';
foreach ($view['attributes'] as $key => $value) {
    if ($value === true) {
        $attrs .= ' '.h($key);
    } elseif ($value !== false && $value !== null) {
        $attrs .= ' '.h($key).'="'.h($value).'"';
    }
}
$id = 'field-'.$view['name'];
?>
<div class="form-field">
    <label class="form-label" for="<?=h($id)?>"><?=h($view['label'])?></label>
    <?php if ($view['type'] === 'select'): ?>
        <select class="form-select" id="<?=h($id)?>" name="<?=h($view['name'])?>"<?=$attrs?>>
            <?php foreach ($view['options'] as $value => $label): ?>
                <option value="<?=h($value)?>"<?= (string)$value === (string)$view['value'] ? ' selected' : '' ?>><?=h($label)?></option>
            <?php endforeach; ?>
        </select>
    <?php elseif ($view['type'] === 'textarea'): ?>
        <textarea class="form-control" id="<?=h($id)?>" name="<?=h($view['name'])?>"<?=$attrs?>><?=h($view['value'])?></textarea>
    <?php else: ?>
        <input class="form-control" id="<?=h($id)?>" name="<?=h($view['name'])?>" type="<?=h($view['type'])?>"
               value="<?=h($view['value'])?>"<?=$attrs?>>
    <?php endif; ?>
</div>
