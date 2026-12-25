<?php

function passwordChecklist(string $prefix, int $min = 8, string $class = ''): string
{
	$rules = [
		'Len' => _h('pwd.req_len_configured', ['min' => $min]),
		'Upper' => _h('pwd.req_upper'),
		'Digit' => _h('pwd.req_digit'),
		'Spec' => _h('pwd.req_special'),
	];
	$items = '';
	foreach ($rules as $rule => $text) {
		$items .= '<li id="' . $prefix . 'Req' . $rule . '">' . $text . '<span class="visually-hidden">: ' . _h('pwd.req_met') . '</span></li>';
	}
	return '<div class="pwd-meter"><div class="pwd-meter-fill" id="' . $prefix . 'PwdBar"></div></div>'
		. '<ul class="pwd-reqs' . ($class !== '' ? ' ' . $class : '') . '" id="' . $prefix . 'Reqs">' . $items . '</ul>';
}
