{{-- T76: islas Vue sin parpadeo. Con JS, el fallback Blade de cada isla ([data-island]) va oculto por CSS desde
     el primer render y se ve un skeleton; solo se muestra si la isla falla (data-island-failed) o si a los
     10 s no se ha montado (chunk que no carga). Sin JS no se añade la clase: se ve el Blade de siempre. --}}
<script>
    document.documentElement.classList.add('js-islands');
    setTimeout(function () {
        document.querySelectorAll('[data-island]:not([data-island-mounted])').forEach(function (el) {
            el.setAttribute('data-island-failed', '');
        });
    }, 10000);
</script>
