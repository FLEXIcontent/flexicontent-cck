<?php
$src = file_get_contents(dirname(__DIR__) . '/admin/models/parentclassitem.php');
$start = strpos($src, '$default_state =', strpos($src, 'function setDefaults('));
$code = substr($src, $start, strpos($src, '// Default -- Language', $start) - $start);
$model = new class {
    public $_cparams, $admin, $shown, $state, $allowed;
    public function get($key, $default) {
        if ($key === ($this->admin ? 'usestate_be' : 'usestate_fe')) return $this->shown;
        if ($key === ($this->admin ? 'new_item_state' : 'new_item_state_fe')) return $this->state;
        return $default;
    }
    public function isClient($key) { return $this->admin; }
    public function canSetFormState($state) { return $this->allowed; }
    public function resolve($code) {
        $app = $this->_cparams = $this;
        eval($code);
        return $default_state;
    }
};
foreach ([true, false] as $model->admin) {
    foreach ([-3, -4, 1] as $model->state) {
        foreach ([false, true] as $model->shown) {
            foreach ([false, true] as $model->allowed) {
                $expected = $model->shown && !$model->allowed && $model->state < 0 ? 0 : $model->state;
                if ($model->resolve($code) !== $expected) throw new RuntimeException('Wrong initial publication state');
            }
        }
    }
}
