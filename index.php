<?php
require __DIR__ . '/includes/bootstrap.php';
if (!empty($_SESSION['uid'])) {
    require_login();
    $section = $_SESSION['portal_section'] ?? '';
    unset($_SESSION['portal_section']);
    $anchor = in_array($section, ['book','visits','labs','meds','bills'], true) ? '#' . $section : '';
    redirect(can('portal.self') ? 'portal.php' . $anchor : 'dashboard.php');
}
$services = [
    ['calendar', 'Appointments', 'Choose a doctor, find an available time and book your visit.', 'book'],
    ['stethoscope', 'Consultations', 'Review past visits and instructions from your doctor.', 'visits'],
    ['flask', 'Laboratory results', 'Check the status of your tests and read completed results.', 'labs'],
    ['pill', 'Prescriptions', 'Look up prescribed medicines, doses and schedules.', 'meds'],
    ['heart', 'Health records', 'Review your personal details and recorded allergies.', 'records'],
    ['receipt', 'Bills and receipts', 'See your outstanding balance and previous payments.', 'bills'],
];
$steps = [
    'Book a visit' => 'Choose an available slot in your patient portal or ask the front desk to help.',
    'Check in' => 'Tell the receptionist you’ve arrived so they can add you to the nurse’s queue.',
    'Meet the nurse' => 'The nurse records your vital signs and the reason for your visit.',
    'See your doctor' => 'Discuss your concerns and agree on the next steps with your doctor.',
    'Follow up' => 'Return to the portal for instructions, prescriptions and lab results.',
];
$questions = [
    'How do I get a patient account?' => 'Ask the front desk to check your registration and help you get access. You’ll need a username and password to sign in.',
    'Can I cancel an appointment?' => 'Open My appointments in the patient portal and choose Cancel for an eligible scheduled visit. If you’ve already checked in, speak to the front desk.',
    'Where do I find my verification code?' => 'Follow the prompt after entering your password. For email verification, check your registered inbox and spam folder. For authenticator verification, open your linked authenticator app. If you’ve lost access, contact the clinic administrator.',
    'How do I correct my health records?' => 'Tell the front desk about changes to your contact details or allergies. Ask your care team about corrections to a visit or test result.',
    'Who can see my information?' => 'Your portal shows records linked to your account. Clinic staff have access according to their assigned permissions. Sign out after using a shared device and keep your verification codes private.',
];
$mark = e(asset('assets/img/kalinga.svg'));
$patient = e(url('login.php?entry=patient'));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e(config('app_name')) ?></title>
<link rel="icon" href="<?= $mark ?>">
<script src="<?= e(asset('assets/js/theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= e(asset('assets/css/home.css')) ?>">
<script defer src="<?= e(asset('assets/js/home.js')) ?>"></script>
</head>
<body id="home">
<a class="skip" href="#content">Skip to content</a>
<header><div class="wrap bar">
<a class="brand" href="#home"><img src="<?= $mark ?>" alt="" width="46" height="46">Kalinga</a>
<nav id="links" aria-label="Main">
<a href="#home" aria-current="location">Home</a><a href="#services">Services</a><a href="#about">About</a><a href="#faq">FAQs</a>
</nav>
<div class="tools">
<button id="theme" aria-label="Dark mode" aria-pressed="false"><?= icon('moon') ?><?= icon('sun') ?></button>
<a class="btn small" href="<?= e(url('login.php')) ?>">Sign in <span aria-hidden="true">→</span></a>
<button id="toggle" aria-expanded="false" aria-controls="links" aria-label="Menu"><?= icon('menu') ?><?= icon('close') ?></button>
</div>
</div></header>
<main id="content">
<section class="wrap hero" aria-labelledby="intro">
<div class="copy">
<p class="eyebrow">Community health management system</p>
<h1 id="intro">Better care starts<br>with a connected<br><em>community.</em></h1>
<p class="lead">Book a visit, check your results and keep your care instructions close at hand with Kalinga.</p>
<div class="actions"><a class="btn" href="<?= $patient ?>">Patient portal <span aria-hidden="true">→</span></a><a class="btn outline" href="<?= e(url('login.php?entry=staff')) ?>"><?= icon('badge') ?> Staff sign in</a></div>
</div>
<div class="art"><img src="<?= e(asset('assets/img/community.png')) ?>" width="1402" height="1122" alt="A doctor greeting a grandmother and child at a community clinic in the Philippine hills" fetchpriority="high"></div>
</section>
<section id="services" class="wash"><div class="wrap section">
<p class="eyebrow">Patient services</p><h2>Inside your patient portal</h2>
<div class="cards">
<?php foreach ($services as [$symbol,$label,$detail,$target]): ?>
<a class="card" href="<?= $patient ?>&amp;section=<?= $target ?>">
<?= icon($symbol) ?><h3><?= $label ?></h3><p><?= $detail ?></p><span>Sign in to view <b aria-hidden="true">→</b></span>
</a>
<?php endforeach; ?>
</div></div></section>
<section id="about" class="wrap section">
<p class="eyebrow">About Kalinga</p><h2>From booking to follow-up</h2>
<p class="lead">Kalinga connects patients and clinic staff through a shared visit record. Here’s what to expect when you come in.</p>
<ol><?php foreach ($steps as $label=>$detail): ?><li><h3><?= $label ?></h3><p><?= $detail ?></p></li><?php endforeach; ?></ol>
</section>
<section id="faq" class="wash"><div class="wrap section questions">
<div><p class="eyebrow">FAQs</p><h2>Common questions</h2></div>
<div><?php foreach ($questions as $q=>$answer): ?><details<?= str_starts_with($q, 'Who') ? ' id="privacy"' : '' ?>><summary><?= $q ?></summary><p><?= $answer ?></p></details><?php endforeach; ?></div>
</div></section>
</main>
<footer><div class="wrap"><a class="brand" href="#home"><img src="<?= $mark ?>" width="36" height="36" alt="">Kalinga</a><div class="quick"><a href="#services">Services</a><a href="#faq">FAQs</a><a href="#privacy">Privacy notice</a><a href="<?= $patient ?>">Patient portal</a></div><small>© <?= date('Y') ?> <?= e(config('app_name')) ?> · M3</small></div></footer>
</body></html>
