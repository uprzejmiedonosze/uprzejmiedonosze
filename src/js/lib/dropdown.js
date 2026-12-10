
function makeDropdown() {
    const dropdowns = document.querySelectorAll(".dropdown > button")
    for (let dropdown of dropdowns)
        dropdown.addEventListener("click", event => {
            // currentTarget, bo tłumacz przeglądarki owija napis na przycisku w <font>
            const button = /** @type {HTMLElement} */ (event.currentTarget)
            button.parentElement?.querySelector('.dropdown-content')?.classList.toggle('show')
        })
}


function dropdownClick(event) {
    if (event.target.closest('.dropdown-button')) return
    const dropdowns = document.querySelectorAll(".dropdown-content.show")
    for (let dropdown of dropdowns)
        dropdown.classList.remove('show');
}

window.addEventListener("click", dropdownClick)

export default makeDropdown
