<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const products = ref([]);
const search = ref('');
const loading = ref(true);
const error = ref('');
const selectedProduct = ref(null);
const feedSource = ref('');
const feedMessage = ref('');
const failedImages = ref(new Set());

const filteredProducts = computed(() => {
    const query = search.value.trim().toLowerCase();

    if (! query) {
        return products.value;
    }

    return products.value.filter((product) => searchableText(product).includes(query));
});

const resultText = computed(() => {
    const count = filteredProducts.value.length;

    return count === 1 ? '1 product' : `${count} products`;
});

const sourceLabel = computed(() => (feedSource.value === 'remote' ? 'Live feed' : 'Sample data'));

watch(filteredProducts, (list) => {
    if (! selectedProduct.value) {
        return;
    }

    if (! list.some((product) => product.id === selectedProduct.value.id)) {
        selectedProduct.value = null;
    }
});

onMounted(() => {
    loadProducts();
    window.addEventListener('keydown', closeOnEscape);
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', closeOnEscape);
});

async function loadProducts() {
    loading.value = true;
    error.value = '';

    try {
        const response = await fetch('/api/products', {
            headers: {
                Accept: 'application/json',
            },
        });

        if (! response.ok) {
            throw new Error('Product feed request failed.');
        }

        const payload = await response.json();
        products.value = Array.isArray(payload.products) ? payload.products : [];
        feedSource.value = payload.source || '';
        feedMessage.value = payload.message || '';
    } catch (requestError) {
        error.value = 'Products could not be loaded. Please try again in a moment.';
    } finally {
        loading.value = false;
    }
}

function searchableText(product) {
    return [
        product.name,
        product.description,
        product.price,
        product.brand,
        product.category,
        product.availability,
        ...(product.details || []).flatMap((detail) => [detail.label, detail.value]),
    ]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();
}

function selectProduct(product) {
    selectedProduct.value = product;
}

function closeProduct() {
    selectedProduct.value = null;
}

function closeOnEscape(event) {
    if (event.key === 'Escape') {
        closeProduct();
    }
}

function imageFailed(product) {
    const next = new Set(failedImages.value);
    next.add(product.id);
    failedImages.value = next;
}

function hasImage(product) {
    return product.image && ! failedImages.value.has(product.id);
}

function productInitials(product) {
    return (product.name || 'Product')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((word) => word[0])
        .join('')
        .toUpperCase();
}
</script>

<template>
    <main class="product-app">
        <section class="toolbar" aria-labelledby="page-title">
            <div class="title-block">
                <p class="eyebrow">EURAS catalog</p>
                <h1 id="page-title">Mini Product Search</h1>
            </div>

            <div class="search-panel">
                <label class="search-label" for="product-search">Search products</label>
                <input
                    id="product-search"
                    v-model="search"
                    class="search-input"
                    type="search"
                    placeholder="Search by name, brand, category, or price"
                    autocomplete="off"
                >
            </div>
        </section>

        <section class="status-row" aria-live="polite">
            <span class="result-count">{{ resultText }}</span>
            <span v-if="feedSource" class="source-pill" :class="{ 'source-pill-live': feedSource === 'remote' }">
                {{ sourceLabel }}
            </span>
        </section>

        <p v-if="feedMessage" class="feed-alert">{{ feedMessage }}</p>
        <p v-if="error" class="feed-error">{{ error }}</p>

        <section v-if="loading" class="product-grid" aria-label="Loading products">
            <article v-for="index in 6" :key="index" class="product-card product-card-loading">
                <div class="skeleton skeleton-image"></div>
                <div class="skeleton skeleton-line wide"></div>
                <div class="skeleton skeleton-line"></div>
                <div class="skeleton skeleton-line short"></div>
            </article>
        </section>

        <section v-else-if="filteredProducts.length" class="product-grid" aria-label="Products">
            <article
                v-for="product in filteredProducts"
                :key="product.id"
                class="product-card"
                tabindex="0"
                @click="selectProduct(product)"
                @keydown.enter.prevent="selectProduct(product)"
                @keydown.space.prevent="selectProduct(product)"
            >
                <div class="product-image">
                    <img
                        v-if="hasImage(product)"
                        :src="product.image"
                        :alt="product.name"
                        loading="lazy"
                        @error="imageFailed(product)"
                    >
                    <span v-else>{{ productInitials(product) }}</span>
                </div>

                <div class="product-meta">
                    <div>
                        <p v-if="product.brand || product.category" class="product-kicker">
                            {{ [product.brand, product.category].filter(Boolean).join(' / ') }}
                        </p>
                        <h2>{{ product.name }}</h2>
                    </div>

                    <div class="card-footer">
                        <p class="price">{{ product.price || 'Price unavailable' }}</p>
                        <p v-if="product.availability" class="availability">{{ product.availability }}</p>
                    </div>
                </div>
            </article>
        </section>

        <section v-else class="empty-state" aria-live="polite">
            <h2>No products found</h2>
            <p>Try a different search term.</p>
        </section>

        <div
            v-if="selectedProduct"
            class="detail-backdrop"
            role="presentation"
            @click.self="closeProduct"
        >
            <aside class="detail-drawer" role="dialog" aria-modal="true" :aria-labelledby="`detail-${selectedProduct.id}`">
                <button class="close-button" type="button" aria-label="Close product detail" @click="closeProduct">
                    X
                </button>

                <div class="detail-image">
                    <img
                        v-if="hasImage(selectedProduct)"
                        :src="selectedProduct.image"
                        :alt="selectedProduct.name"
                        @error="imageFailed(selectedProduct)"
                    >
                    <span v-else>{{ productInitials(selectedProduct) }}</span>
                </div>

                <div class="detail-content">
                    <p v-if="selectedProduct.brand || selectedProduct.category" class="product-kicker">
                        {{ [selectedProduct.brand, selectedProduct.category].filter(Boolean).join(' / ') }}
                    </p>
                    <h2 :id="`detail-${selectedProduct.id}`">{{ selectedProduct.name }}</h2>
                    <p class="detail-price">{{ selectedProduct.price || 'Price unavailable' }}</p>
                    <p v-if="selectedProduct.description" class="detail-description">
                        {{ selectedProduct.description }}
                    </p>

                    <dl class="detail-list">
                        <template v-for="detail in selectedProduct.details" :key="`${detail.label}-${detail.value}`">
                            <dt>{{ detail.label }}</dt>
                            <dd>{{ detail.value }}</dd>
                        </template>
                    </dl>
                </div>
            </aside>
        </div>
    </main>
</template>
