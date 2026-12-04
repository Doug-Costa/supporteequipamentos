<?php
/**
 * Support Equipamentos — envio do formulário de contato por e-mail (mail()/sendmail do servidor).
 * Recebe POST do formulário (assets/js/main.js) e responde JSON: {"ok": bool, "msg": string}
 */
declare(strict_types=1);

const DESTINO   = 'marcella@supportequipamento.com.br';
const REMETENTE = 'marcella@supportequipamento.com.br'; // remetente do próprio domínio (SPF ok)
const LIMITE_POR_HORA = 5;                                // envios por IP por hora

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function responder(int $status, bool $ok, string $msg): void
{
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Lê um campo do POST, limita o tamanho e (se for de uma linha) remove quebras — evita injeção de cabeçalho. */
function campo(string $nome, int $max, bool $umaLinha = true): string
{
    $v = (string)($_POST[$nome] ?? '');
    $v = str_replace("\0", '', $v);
    if ($umaLinha) {
        $v = preg_replace('/[\r\n\t]+/', ' ', $v) ?? '';
    } else {
        $v = str_replace("\r\n", "\n", $v);
    }
    $v = trim($v);
    return mb_substr($v, 0, $max, 'UTF-8');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responder(405, false, 'Método não permitido.');
}

// Armadilha anti-robô: campo invisível que pessoas não preenchem
if (trim((string)($_POST['website'] ?? '')) !== '') {
    responder(200, true, 'Mensagem enviada.');
}

$nome     = campo('nome', 100);
$email    = campo('email', 150);
$telefone = campo('telefone', 40);
$assunto  = campo('assunto', 150);
$mensagem = campo('mensagem', 5000, false);

if ($nome === '' || $assunto === '' || $mensagem === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    responder(422, false, 'Preencha os campos obrigatórios com dados válidos.');
}

// Limite simples de envios por IP (protege contra abuso)
$ip      = (string)($_SERVER['REMOTE_ADDR'] ?? '0');
$arquivo = rtrim(sys_get_temp_dir(), '/\\') . '/support_form_' . hash('sha256', $ip . __FILE__);
$agora   = time();
$envios  = [];
if (is_file($arquivo)) {
    $envios = array_filter(
        array_map('intval', explode(',', (string)file_get_contents($arquivo))),
        static fn(int $t): bool => $t > $agora - 3600
    );
}
if (count($envios) >= LIMITE_POR_HORA) {
    responder(429, false, 'Muitas mensagens em pouco tempo. Tente novamente mais tarde ou fale pelo WhatsApp.');
}

$corpo = "Nova mensagem pelo site supportequipamento.com.br\n"
       . "------------------------------------------------\n"
       . "Nome: {$nome}\n"
       . "E-mail: {$email}\n"
       . ($telefone !== '' ? "Telefone: {$telefone}\n" : '')
       . "Assunto: {$assunto}\n\n"
       . "Mensagem:\n{$mensagem}\n\n"
       . "------------------------------------------------\n"
       . 'Enviado em ' . date('d/m/Y H:i') . " — responda este e-mail para falar com o cliente.\n";

$titulo = '=?UTF-8?B?' . base64_encode('[Site] ' . $assunto) . '?=';
$nomeRemetente = '=?UTF-8?B?' . base64_encode('Site Support Equipamentos') . '?=';

$cabecalhos = implode("\r\n", [
    "From: {$nomeRemetente} <" . REMETENTE . '>',
    "Reply-To: {$email}",
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: SupportSite',
]);

$enviado = mail(DESTINO, $titulo, $corpo, $cabecalhos, '-f' . REMETENTE);

if (!$enviado) {
    responder(500, false, 'Não foi possível enviar agora. Tente pelo WhatsApp ou telefone.');
}

$envios[] = $agora;
@file_put_contents($arquivo, implode(',', $envios), LOCK_EX);

responder(200, true, 'Mensagem enviada! Retornaremos em breve.');
