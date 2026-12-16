<?php /** Regra da presença, igual para as duas casas (ver src/Coleta/Presenca.php). */ ?>
<details class="regra">
  <summary>Como a presença é calculada</summary>
  <p>A regra é a mesma para deputados e senadores. Contamos as votações nominais do plenário registradas no app desde o início da legislatura atual, só nos dias em que o parlamentar estava em exercício (licenças e suplências ficam fora da conta).</p>
  <ul>
    <li><strong>Presente:</strong> votou sim, não, abstenção ou obstrução, presidiu a sessão, ou marcou presença sem votar.</li>
    <li><strong>Ausência justificada:</strong> licença, missão oficial ou atividade parlamentar fora do plenário. Só o Senado publica essas justificativas; na Câmara toda ausência aparece sem justificativa.</li>
    <li><strong>Presença</strong> = votações em que esteve presente ÷ votações nominais no período.</li>
  </ul>
  <p class="nota">Entram as votações nominais de projetos acompanhados pelo app (PL, PEC, PLP, MPV, PDL e PLV). Votações simbólicas e secretas não registram cada parlamentar e ficam fora. Enquanto o app ainda não consultou na Câmara os períodos em exercício de um deputado, a conta começa no primeiro voto registrado dele na legislatura (estimativa, corrigida automaticamente depois). O número não é o índice oficial de presença das casas, que conta presença nas sessões.</p>
</details>
